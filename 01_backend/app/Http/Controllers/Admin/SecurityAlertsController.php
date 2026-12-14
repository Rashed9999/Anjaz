<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-OWNER-CONTROL-360 · J — **دورةُ حادثٍ أمنيّ: تُفتح وتُغلق بأثر.**
 *
 * المشكلة المقيسة: `security_alerts` تُكتب وتُعدّ في لوحة القيادة (حيث
 * `status = 'new'`)، **ولا كودَ واحدٍ يحوّل حالتها**. فكلُّ تنبيهٍ يبقى
 * «جديدًا» إلى الأبد: عدّادُ «يتطلب انتباهك» لا ينزل أبدًا، واللوحةُ تعلّم
 * صاحبها تجاهل التنبيه — وهو أسوأ من غياب التنبيه.
 *
 * وهذه الشاشةُ تعطي التنبيهَ دورةً: جديد → مُطّلع (عينٌ رأته) →
 * مُعالَج (بقرارٍ مكتوب) → أو إعادة فتحٍ إن عاد. والاعتمادُ لا يعني «آمن»:
 * لا يمسّ حالة الحساب ولا يرفع حظرًا — ذاك قرارٌ آخر بمسارٍ آخر.
 */
class SecurityAlertsController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): View
    {
        $status = (string) $request->query('status', 'open');
        $rows = collect();

        if (Schema::hasTable('security_alerts')) {
            $query = DB::table('security_alerts')->orderByDesc('id');
            if ($status === 'open') {
                $query->whereIn('status', ['new', 'acknowledged']);
            } elseif ($status !== 'all') {
                $query->where('status', $status);
            }
            $rows = $query->paginate(25)->withQueryString();
        }

        return view('admin-views.amial.sentinel.alerts', [
            'alerts' => $rows,
            'status' => $status,
        ]);
    }

    public function acknowledge(Request $request, int $id): RedirectResponse
    {
        return $this->transition($request, $id, from: ['new'], to: 'acknowledged', action: 'SECURITY_ALERT_ACKNOWLEDGED');
    }

    public function resolve(Request $request, int $id): RedirectResponse
    {
        return $this->transition($request, $id, from: ['new', 'acknowledged'], to: 'resolved', action: 'SECURITY_ALERT_RESOLVED', requireReason: true);
    }

    public function reopen(Request $request, int $id): RedirectResponse
    {
        return $this->transition($request, $id, from: ['resolved', 'acknowledged'], to: 'new', action: 'SECURITY_ALERT_REOPENED', requireReason: true);
    }

    /** @param array<int,string> $from */
    private function transition(
        Request $request,
        int $id,
        array $from,
        string $to,
        string $action,
        bool $requireReason = false,
    ): RedirectResponse {
        $data = $request->validate([
            'note' => [$requireReason ? 'required' : 'nullable', 'string', 'min:5', 'max:500'],
        ]);

        try {
            DB::transaction(function () use ($request, $id, $from, $to, $action, $data) {
                $alert = DB::table('security_alerts')->where('id', $id)->lockForUpdate()->first();
                if ($alert === null) {
                    throw new \RuntimeException('التنبيه غير موجود.');
                }
                if (! in_array((string) $alert->status, $from, true)) {
                    throw new \RuntimeException('تغيّرت حالة التنبيه — حدّث الصفحة (الحالة الآن: '.$alert->status.').');
                }

                $changes = ['status' => $to, 'updated_at' => now()];
                if ($to === 'acknowledged' || $to === 'resolved') {
                    $changes['acknowledged_by'] = $request->user()?->id;
                    $changes['acknowledged_at'] = $alert->acknowledged_at ?: now();
                }
                DB::table('security_alerts')->where('id', $id)->update($changes);

                // قرارٌ أمنيّ: أثرٌ حرج أو لا انتقال.
                $this->audit->recordCritical([
                    'actor_type' => 'admin',
                    'actor_user_id' => $request->user()?->id,
                    'subject_type' => 'user',
                    'subject_id' => (string) ($alert->admin_id ?? ''),
                    'action' => $action,
                    'decision_code' => strtoupper($to),
                    'reason' => mb_substr((string) ($data['note'] ?? ''), 0, 255),
                    'severity' => 'warning',
                    'context' => [
                        'alert_id' => $id,
                        'alert_type' => (string) $alert->alert_type,
                        'from' => (string) $alert->status,
                        'to' => $to,
                    ],
                ]);
            }, 3);
        } catch (\RuntimeException $e) {
            Toastr::error($e->getMessage());
            return back();
        }

        Toastr::success(match ($to) {
            'acknowledged' => 'سُجّل الاطّلاع على التنبيه.',
            'resolved' => 'أُغلق التنبيه بقرارٍ مكتوب.',
            default => 'أُعيد فتح التنبيه.',
        });

        return back();
    }
}
