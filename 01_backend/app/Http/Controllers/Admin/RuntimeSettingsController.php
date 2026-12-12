<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\OpsAlertService;
use App\Services\RuntimeConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * AMIAL-OPERATIONAL-CONFIG-001 — شاشة الإعدادات التشغيلية الموحّدة وتطبيق العميل.
 */
class RuntimeSettingsController extends Controller
{
    public const GROUP_LABELS = [
        'app' => ['title' => 'تطبيق العميل والواجهات', 'icon' => '📱', 'desc' => 'إصدارات التطبيق، إظهار/إخفاء بطاقات الخدمات، التسجيل الذاتي، وتجميد التجار المؤجلين.'],
        'muwathaq' => ['title' => 'جسر موثّق والهوية', 'icon' => '🪪', 'desc' => 'إعدادات الاتصال بجسر موثّق، إثبات الهاتف، وأوضاع ترقية المستوى ومراجعة السكن.'],
        'finance' => ['title' => 'الوكلاء والسياسات المالية', 'icon' => '💰', 'desc' => 'سقوف شحن الوكلاء، نافذة التسوية اليومية، وسقوف ورسوم الدفع الآمن والتبرعات والصندوق العائلي.'],
        'alerts' => ['title' => 'قنوات الإنذار والرصد', 'icon' => '🔔', 'desc' => 'بريد وأرقام واتساب للإنذارات التشغيلية الحرجة والمصالحة الليلية مع فحص وصول فوري.'],
        'otp' => ['title' => 'توجيه OTP ودعوات التفعيل', 'icon' => '🔐', 'desc' => 'قنوات رموز التحقق للتسجيل والتفعيل واستعادة كلمة المرور ونافذة الـ 72 ساعة.'],
        'messaging' => ['title' => 'بوابات SMSGate وResend', 'icon' => '✉️', 'desc' => 'إعدادات ومفاتيح خادم الرسائل الخاص وبريد Resend المشفّرة.'],
        'sentinel' => ['title' => 'الحارس الأمني (Sentinel)', 'icon' => '🛡️', 'desc' => 'وضع المراقبة/الحظر، عتبات المخاطر، وعناوين IP الموثوقة المستثناة.'],
    ];

    public function __construct(
        private readonly RuntimeConfigService $runtime,
        private readonly AuditService $audit,
    ) {}

    public function index(Request $request): View
    {
        $activeTab = (string) $request->query('tab', 'app');
        if (! isset(self::GROUP_LABELS[$activeTab])) {
            $activeTab = 'app';
        }

        return view('admin-views.amial.runtime-settings.index', [
            'groupsMeta' => self::GROUP_LABELS,
            'catalog' => $this->runtime->catalogForAdmin(),
            'history' => $this->runtime->recentHistory(30),
            'activeTab' => $activeTab,
            'canUpdate' => (bool) $request->user()?->hasPlatformPermission('platform.settings.update'),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'group' => ['nullable', 'string', 'max:40'],
            'settings' => ['required', 'array'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $definitions = $this->runtime->definitions();
        $groupFilter = isset($data['group']) && $data['group'] !== '' ? (string) $data['group'] : null;

        $filtered = [];
        foreach ((array) $data['settings'] as $key => $val) {
            if (! is_string($key) || ! isset($definitions[$key])) {
                continue;
            }
            if ($groupFilter !== null && ($definitions[$key]['group'] ?? '') !== $groupFilter) {
                continue;
            }
            $filtered[$key] = $val;
        }

        $result = $this->runtime->updateMany(
            $filtered,
            (string) $data['reason'],
            Auth::guard('user')->id(),
            $request->ip(),
        );

        // إن ضُبطت قناة إنذار خارجية نُغلق تلقائياً عطل غياب القناة المفتوح سابقاً.
        if (array_intersect(['alerts.ops_emails', 'alerts.ops_whatsapp_numbers'], $result['updated']) !== []) {
            $this->autoResolveMissingAlertChannelError();
        }

        return new JsonResponse([
            'success' => true,
            'code' => 'SAVED',
            'message' => count($result['updated']) > 0
                ? 'تم حفظ وتطبيق ' . count($result['updated']) . ' إعداد تشغيلي فوراً وتوثيقه في سجل التدقيق.'
                : 'لم تتغير أي قيمة مقارنةً بالإعدادات المحفوظة حالياً.',
            'errors' => (object) [],
            'meta' => $result,
        ]);
    }

    public function testAlert(Request $request, OpsAlertService $alerts): JsonResponse
    {
        $emails = array_values(array_filter((array) config('amial.reconciliation.alert_emails', [])));
        $numbers = array_values(array_filter((array) config('amial.reconciliation.alert_numbers', [])));

        if ($emails === [] && $numbers === []) {
            return new JsonResponse([
                'success' => false,
                'code' => 'ALERT_CHANNEL_EMPTY',
                'message' => 'احفظ بريداً إلكترونياً أو رقم واتساب واحداً على الأقل في تبويب قنوات الإنذار قبل إرسال الفحص.',
                'errors' => (object) [],
                'meta' => (object) [],
            ], 422);
        }

        $actorId = Auth::guard('user')->id();
        $sent = $alerts->raise(
            'ops.manual_test_probe',
            'فحص قناة الإنذار التشغيلي من لوحة الإدارة',
            'رسالة تحقق يدوية أُرسلت من شاشة الإعدادات التشغيلية للتأكد من جاهزية وصول الإنذارات.'
        );

        $this->audit->record([
            'actor_type' => 'admin',
            'actor_user_id' => $actorId,
            'subject_type' => 'ops_alert',
            'subject_id' => 'manual_test_probe',
            'action' => 'OPS_ALERT_TEST_TRIGGERED',
            'decision_code' => $sent ? 'DELIVERED' : 'DELIVERY_FAILED',
            'reason' => 'Manual operational alert channel test from admin panel',
            'severity' => 'info',
            'context' => [
                'emails_count' => count($emails),
                'whatsapp_count' => count($numbers),
                'sent' => $sent,
            ],
        ]);

        if ($sent) {
            $this->autoResolveMissingAlertChannelError();
        }

        return new JsonResponse([
            'success' => $sent,
            'code' => $sent ? 'ALERT_SENT' : 'ALERT_SEND_FAILED',
            'message' => $sent
                ? 'خرج الإنذار التجريبي بنجاح عبر القناة الخارجية المضبوطة.'
                : 'سُجّل الفحص داخلياً لكن تعذّر الإيصال الخارجي — راجع مفتاح Resend أو بوابة واتساب.',
            'errors' => (object) [],
            'meta' => ['sent' => $sent],
        ], $sent ? 200 : 422);
    }

    private function autoResolveMissingAlertChannelError(): void
    {
        try {
            $emails = array_filter((array) config('amial.reconciliation.alert_emails', []));
            $numbers = array_filter((array) config('amial.reconciliation.alert_numbers', []));
            if (($emails !== [] || $numbers !== []) && Schema::hasTable('system_errors')) {
                $fp = hash('sha256', 'ops|' . OpsAlertService::NO_CHANNEL_KEY);
                DB::table('system_errors')
                    ->where('fingerprint', $fp)
                    ->whereIn('status_flag', ['open', 'acknowledged'])
                    ->update([
                        'status_flag' => 'resolved',
                        'resolved_by_user_id' => Auth::guard('user')->id(),
                        'resolved_at' => now(),
                        'note' => 'تم ضبط قناة إنذار خارجية من شاشة الإعدادات التشغيلية.',
                        'updated_at' => now(),
                    ]);
            }
        } catch (\Throwable) {
            // best-effort cleanup
        }
    }
}
