<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SystemHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * AMIAL-OBSERVABILITY-001 — **مركزُ صحّة النظام في اللوحة.**
 *
 * ══════════════════════════════════════════════════════════════════════
 * تطلبه `amial-admin-command` بنصّها: «# SYSTEM HEALTH» و«# ERROR CENTER
 * — Connect the Error Code Engine to Admin». ولم يكن مبنيّاً.
 *
 * **وكلُّ رقمٍ هنا يُحسب من مصدره** (القاعدة السادسة): الحالةُ من فحصٍ
 * يجري الآن، والتاريخُ من `system_health_checks`، والأخطاءُ من
 * `system_errors`. لا رقمَ مخزَّنٌ يُقرأ ويُصدَّق.
 */
class SystemHealthController extends Controller
{
    /** لغةُ الخدمة الأصليّة ⇒ لغةُ العرض. */
    private const STATE = [
        'healthy' => 'up', 'warning' => 'degraded', 'unhealthy' => 'down',
    ];

    public function index(SystemHealthService $health)
    {
        // **الآنَ لا آخرَ نبضة**: النبضةُ قد تكون قبل خمس دقائق، والمشرفُ
        // يفتح الصفحة ليعرف الحالةَ الآن.
        //
        // **ومن `checkAll()` نفسِها** — الخدمةُ مبنيّةٌ منذ P0-MONITORING،
        // وبناءُ فحصٍ ثانٍ يجعل للصحّة مصدرَين يختلفان. (وقد كتبتُ واحداً
        // ثانياً فعلاً ثمّ نُزع: أمسكه `ApiContractLivenessTest` بانهيار
        // `/api/v1/amial/ping` — والدرسُ أنّ ما يُكتب فوق ملفٍّ قائمٍ يُقرأ
        // أوّلاً.)
        $result = $health->checkAll();

        $now = [];
        foreach ($result['checks'] as $component => $c) {
            $now[] = [
                'component' => $component,
                'state' => self::STATE[$c['status']] ?? 'degraded',
                'latency_ms' => isset($c['latency_ms']) ? (int) round($c['latency_ms']) : null,
                'detail' => $c['message'] ?? null,
            ];
        }

        $overall = self::STATE[$result['status']] ?? 'degraded';

        // تاريخُ أربعٍ وعشرين ساعة — لكلّ قطعةٍ عددُ ما سقط فيه.
        $since = now()->subDay();

        $history = DB::table('system_health_checks')
            ->select('component', 'state', DB::raw('COUNT(*) as n'))
            ->where('checked_at', '>=', $since)
            ->groupBy('component', 'state')
            ->get()
            ->groupBy('component');

        // **آخرُ انقطاعٍ يُسمّى بوقته** — «لا انقطاع» تُقال صراحةً ولا
        // تُترك فراغاً يُقرأ كما يشاء القارئ.
        $lastDown = DB::table('system_health_checks')
            ->where('state', 'down')
            ->orderByDesc('checked_at')
            ->first();

        // ══════════════════════════════════════════════════════════════
        //  **الاسمُ `$errors` محجوزٌ في Blade** — وهو `ViewErrorBag` الذي
        //  يقرؤه القالبُ الأمّ (`layouts/admin/app.blade.php:93`) بـ
        //  `$errors->any()`. ومتغيّرٌ بهذا الاسم من المتحكّم **يحجبه**،
        //  فتُستدعى `any()` على `Collection` لا تملكها ⇒ ٥٠٠.
        //
        //  ولا يظهر في أيّ اختبار وحدة: العطلُ في القالب الأمّ لا في هذا.
        //  **وأمسكه صاحبُ المشروع بعد الدفع بدقائق** — لأنّ البوّابةَ لم
        //  تكن تفتح هذه الصفحة.
        // ══════════════════════════════════════════════════════════════
        $defects = DB::table('system_errors')
            ->when(request()->boolean('resolved'),
                fn ($q) => $q->where('status_flag', 'resolved'),
                fn ($q) => $q->where('status_flag', '!=', 'resolved'))
            ->orderByDesc('last_seen_at')
            ->limit(50)
            ->get();

        $counts = [
            'open' => DB::table('system_errors')->where('status_flag', 'open')->count(),
            'ack' => DB::table('system_errors')->where('status_flag', 'acknowledged')->count(),
            'resolved' => DB::table('system_errors')->where('status_flag', 'resolved')->count(),
            'today' => DB::table('system_errors')
                ->whereDate('last_seen_at', today())->count(),
        ];

        // **هل النبضُ يعمل أصلاً؟** جدولٌ فارغٌ يعني أنّ المهمّةَ المجدولة
        // لا تجري — وصفحةٌ خضراءُ فوق راصدٍ ميّتٍ أسوأ من صفحةٍ حمراء.
        $lastBeat = DB::table('system_health_checks')->max('checked_at');

        // **وهل يخرج الإنذارُ من الخادم أصلاً؟** (AMIAL-PROD-READINESS-001)
        //
        // كلُّ ما فوق يُكتب في جدولين، ويُقرأ من هذه الصفحة وحدَها. فإن لم
        // تكن ثَمّ قناةٌ خارجيّة، فالمشرفُ **هو** جهازُ الرصد — وقاعدةُ
        // المشروع تقول إنّه لم يعد كذلك. فتُقال الفجوةُ حيث تُقرأ، لا
        // تُترك سطراً في سجلّ.
        $hasAlertChannel = \App\Services\OpsAlertService::hasExternalChannel();

        return view('admin-views.amial.system.health', compact(
            'now', 'overall', 'history', 'lastDown', 'defects', 'counts',
            'lastBeat', 'hasAlertChannel'));
    }

    public function retryBackup(Request $request, int $id)
    {
        $incident = DB::table('system_errors')->where('id', $id)
            ->where('status_flag', '!=', 'resolved')->whereIn('exception', ['backup.failed', 'backup.corrupt'])->first();
        abort_unless($incident, 404);
        $lock = \Illuminate\Support\Facades\Cache::lock('ops:retry-backup', 3600);
        if (! $lock->get()) {
            return back()->with('backup_result', 'توجد محاولة نسخ قيد التنفيذ.');
        }
        try {
            $success = \Illuminate\Support\Facades\Artisan::call('amial:backup', ['--no-cleanup' => true]) === 0;
            if ($success) {
                DB::table('system_errors')->where('id', $id)->where('occurrences', $incident->occurrences)
                    ->update(['status_flag' => 'resolved', 'resolved_by_user_id' => $request->user()->id,
                        'resolved_at' => now(), 'updated_at' => now()]);
            }
            return back()->with('backup_result', $success ? 'اكتمل النسخ وفحص الأرشيف.' : 'فشلت المحاولة. راجع أحدث تنبيه.');
        } finally {
            $lock->release();
        }
    }

    /** يُغيّر حالةَ خطأ: أُقرَّ به · حُلّ · أُعيد فتحُه. */
    public function updateError(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status_flag' => 'required|in:open,acknowledged,resolved',
            'note' => 'required|string|min:10|max:500',
            'previous' => 'required|in:open,acknowledged,resolved',
            'occurrences' => 'required|integer|min:0',
        ]);

        return DB::transaction(function () use ($request, $id, $data): JsonResponse {
            $row = DB::table('system_errors')->where('id', $id)->lockForUpdate()->first();
            if (!$row) {
                return response()->json(['success' => false, 'message' => 'العطل غير موجود'], 404);
            }
            if ($row->status_flag !== $data['previous'] || (int) $row->occurrences !== (int) $data['occurrences']) {
                return response()->json([
                    'success' => false,
                    'code' => 'STALE_INCIDENT',
                    'message' => 'تغيّر العطل منذ فتح الصفحة. حدّث الصفحة أولاً.',
                ], 409);
            }
            $resolved = $data['status_flag'] === 'resolved';
            DB::table('system_errors')->where('id', $id)->update([
                'status_flag' => $data['status_flag'],
                'note' => $data['note'],
                'resolved_by_user_id' => $resolved ? $request->user()->id : null,
                'resolved_at' => $resolved ? now() : null,
                'updated_at' => now(),
            ]);
            app(\App\Services\AuditService::class)->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $request->user()->id,
                'subject_type' => 'system_error',
                'subject_id' => (string) $id,
                'action' => 'SYSTEM_ERROR_STATUS_CHANGED',
                'decision_code' => strtoupper($data['status_flag']),
                'reason' => $data['note'],
                'context' => ['previous' => $row->status_flag, 'occurrences' => $row->occurrences],
            ]);

            return response()->json(['success' => true, 'message' => 'حُدّثت الحالة']);
        });
    }

    public function runCheck(Request $request)
    {
        $healthy = \Illuminate\Support\Facades\Artisan::call('amial:health-check') === 0;
        app(\App\Services\AuditService::class)->record([
            'actor_type' => 'admin',
            'actor_user_id' => $request->user()?->id,
            'subject_type' => 'system_health',
            'subject_id' => 'manual_check',
            'action' => 'SYSTEM_HEALTH_CHECK_TRIGGERED',
            'decision_code' => 'CHECKED',
            'reason' => 'Manual health heartbeat check from admin panel',
            'severity' => 'info',
        ]);

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => 'نُفّذ فحص النبض وسُجّلت الحالة الحالية.']);
        }

        return back()->with('backup_result', $healthy
            ? 'اكتمل فحص النبض. راجع تفاصيل المكونات في سجل الصحة.'
            : 'سجّل فحص النبض مشكلة. راجع تشخيص المكونات.');
    }

    public function dispatchMuwathaq(Request $request)
    {
        $exit = \Illuminate\Support\Facades\Artisan::call('muwathaq:dispatch-pending', ['--limit' => 100]);
        app(\App\Services\AuditService::class)->record([
            'actor_type' => 'admin',
            'actor_user_id' => $request->user()?->id,
            'subject_type' => 'muwathaq_outbox',
            'subject_id' => 'dispatch_pending',
            'action' => 'MUWATHAQ_OUTBOX_DISPATCH_TRIGGERED',
            'decision_code' => $exit === 0 ? 'DISPATCHED' : 'DISPATCH_WARNING',
            'reason' => 'Manual dispatch of pending Muwathaq applications from System Health',
            'severity' => 'info',
        ]);

        $msg = $exit === 0
            ? 'شُغّلت دورة إرسال الطلبات المعلّقة إلى جسر موثّق بنجاح.'
            : 'انتهت محاولة الإرسال بتحذير — راجع إعداد رابط جسر موثّق.';

        if ($request->expectsJson()) {
            return response()->json(['success' => $exit === 0, 'message' => $msg], $exit === 0 ? 200 : 422);
        }

        return back()->with('backup_result', $msg);
    }
}
