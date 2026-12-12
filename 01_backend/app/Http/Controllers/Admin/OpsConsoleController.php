<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\OpsHealthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * AMIAL-OPS-CONSOLE-001 — شاشة التشغيل لفريق الصيانة.
 *
 * **لماذا وُجدت:** كل ما بُني من رصدٍ كان يصبّ حيث لا يصل إليه مشغّل —
 * سطرٌ في ملفّ سجلّ، أو أمرٌ يُكتب على الخادم. فبقي «لماذا لم يصل إيصال هذا
 * العميل؟» بلا جواب، والجواب موجود.
 *
 * والقاعدة التي تحكم هذه الشاشة: **كل ما يحتاجه المشغّل يظهر هنا، وكل ما
 * يفعله يُسجَّل**. فإعادة تشغيل مهمّة فاشلة فعلٌ يُغيّر حال النظام، ومن حقّ
 * من يأتي بعده أن يعرف من أعادها ومتى.
 */
class OpsConsoleController extends Controller
{
    public function __construct(
        private readonly OpsHealthService $health,
        private readonly AuditService $audit,
    ) {
    }

    public function index(Request $request)
    {
        return view('admin-views.amial.ops.index', [
            'snapshot' => $this->health->snapshot(),
            'canRetry' => $request->user()->hasPlatformPermission('platform.ops.retry'),
        ]);
    }

    /**
     * إعادة تشغيل المهامّ الفاشلة لصنف واحد من الأخطاء.
     *
     * لا تُعاد الفاشلة كلّها دفعةً واحدة: أكثرها يفشل للسبب نفسه، فإعادتها
     * قبل إصلاحه تُغرق الطابور وتُخفي الفشل الجديد بين القديم.
     */
    public function retry(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'uuid' => 'required|string|max:64',
            'scope' => 'required|in:one,group',
        ]);

        $lock = \Illuminate\Support\Facades\Cache::lock('amial:ops:retry', 300);
        if (!$lock->get()) {
            return back()->with('error', 'تجري إعادة محاولة أخرى. حدّث الصفحة.');
        }

        try {
            $group = collect($this->health->failedSummary()['groups'])
                ->firstWhere('sample_uuid', $data['uuid']);
            if (!$group) {
                return back()->with('error', 'تغيّرت قائمة المهام. راجعها قبل المحاولة.');
            }
            $uuids = [$data['uuid']];
            if ($data['scope'] === 'group') {
                if (!hash_equals(hash('sha256', implode(',', $group['uuids'])), (string) $request->input('snapshot'))) {
                    return back()->with('error', 'تغيّر الصنف منذ عرضه. راجع العدد مجدداً.');
                }
                $uuids = $group['uuids'];
            }

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $request->user()->id,
                'subject_type' => 'failed_job',
                'subject_id' => (string) $data['uuid'],
                'action' => 'ops_retry',
                'decision_code' => 'OPS_RETRY',
                'reason' => 'طلب إعادة تشغيل من شاشة التشغيل',
                'severity' => 'notice',
                'context' => ['scope' => $data['scope'], 'count' => count($uuids), 'queue' => $group['queue']],
            ]);
            $sent = 0;
            foreach ($uuids as $uuid) {
                if (Artisan::call('queue:retry', ['id' => [$uuid]]) !== 0
                    || DB::table('failed_jobs')->where('uuid', $uuid)->exists()) {
                    return back()->with('error', "تعذر تأكيد الإعادة بعد {$sent} مهمة. راجع الطابور.");
                }
                $sent++;
            }

            return back()->with('success', $sent . ' مهمّة أُعيدت إلى الطابور. راقب نتيجة التنفيذ.');
        } finally {
            $lock->release();
        }
    }

    /**
     * تشخيص توليد الـ PDF لإيصال بعينه — نفس ما يفعله amial:pdf-doctor.
     *
     * وُضع هنا لأن الجواب كان يحتاج وصولاً إلى سطر أوامر الخادم، وهو ما لا
     * يملكه فريق الصيانة ولا ينبغي أن يملكه لأجل سؤال تشخيصيّ.
     */
    public function pdfDoctor(Request $request): RedirectResponse
    {
        $data = $request->validate(['receipt_id' => 'required|integer|min:1']);

        Artisan::call('amial:pdf-doctor', ['--receipt' => $data['receipt_id']]);

        return back()->with('doctor_output', Artisan::output());
    }
}
