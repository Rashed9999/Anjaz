<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Kyc\IdentityExpiryService;
use App\Services\Kyc\ProfileChangeRequestService;
use App\Services\EncryptionService;
use App\Services\PiiAccessAuditService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * AMIAL-PROFILE-CHANGE-003 — **شاشةُ طلبات تحديث البيانات.**
 *
 * ══════════════════════════════════════════════════════════════════════
 * **وخدمةٌ بلا مدخلٍ ليست مبنيّة.** هذا المتحكّمُ هو ما يجعل
 * `ProfileChangeRequestService` شيئاً يُستعمَل لا صنفاً في مجلَّد.
 *
 * **ولا `update` ولا `edit` في هذا الملفّ عمداً**: أفعالُه `open` (يفتح
 * طلباً) و`decide` (يعتمد أو يرفض). **ولا فعلَ واحدٌ يكتب قيمةً يُدخلها
 * الموظّف** — القيمةُ من صاحب الحساب وحدَه، وهذا هو الفرقُ كلُّه بين
 * «طلبِ تحديث» و«زرِّ تعديل».
 */
class ProfileChangeRequestController extends Controller
{
    public function __construct(
        private readonly ProfileChangeRequestService $requests,
        private readonly IdentityExpiryService $expiry,
        private readonly PiiAccessAuditService $pii,
        private readonly EncryptionService $encryption,
    ) {
    }

    public function page(Request $request)
    {
        $queue = $this->requests->pendingQueueForReviewer($request->user());
        $this->pii->logBatchAccess(
            actorUserId: (int) $request->user()->id,
            subjectType: 'user',
            subjectIds: array_column($queue, 'user_id'),
            fieldName: 'profile_change_requests',
            accessType: 'view',
            accessReason: 'عرض قائمة طلبات تحديث بيانات العميل',
            requireRecorded: true,
        );

        if (! $request->user()->hasPlatformPermission('platform.customers.pii.reveal')) {
            foreach ($queue as &$row) {
                $row['phone'] = $this->encryption->maskPhone((string) ($row['phone'] ?? '')) ?? '—';
            }
            unset($row);
        }

        return view('admin-views.amial.kyc.change-requests', [
            'queue' => $queue,
            'fields' => ProfileChangeRequestService::CHANGEABLE,
            'needsDocument' => ProfileChangeRequestService::NEEDS_DOCUMENT,
            'resetsVerification' => ProfileChangeRequestService::RESETS_VERIFICATION,
        ]);
    }

    // **ولا نقطةَ `queue` ها هنا.** بُنيت أوّلَ مرّةٍ ثمّ أمسكها
    // `AdminPanelDeadEndpointGuardTest`: تكرارٌ لِما تعرضه الصفحةُ من
    // الخادم أصلاً، **ولا قالبَ يناديها**. فحُذفت ولم تُعفَ — والإعفاءُ
    // على شيفرةٍ ميّتةٍ يُبقيها ويُسكت الحارس.

    /** الدعمُ يفتح طلباً نيابةً عن العميل — ولا يملأ قيمةً. */
    public function open(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'field' => ['required', 'string', 'max:60'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'reason.min' => 'اذكر سببَ الطلب — وطلبٌ بلا سببٍ لا يُراجَع.',
        ]);

        try {
            $this->requests->open(
                User::findOrFail($data['user_id']),
                $data['field'],
                (int) $request->user()->id,
                'admin',
                $data['reason'],
            );
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success',
            'فُتح الطلب. **ويملؤه العميلُ من التطبيق** — لا يُكتب من هنا.');
    }

    /** مراجعٌ يحسم — والحمايةُ في الخدمة لا في الشاشة. */
    public function decide(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['nullable', 'string', 'max:500'],
            'owner_code'=>['sometimes','nullable','string','regex:/^[0-9]{6}$/D'],
        ]);
        if (\App\Services\Muwathaq\MuwathaqAccountReviewService::owns(\App\Services\Muwathaq\MuwathaqAccountReviewService::PROFILE, $id)) {
            return back()->with('error', 'هذا الطلب قيد المراجعة في موثّق؛ القرار يُتخذ هناك.');
        }

        try {
            $this->requests->decide(
                $id, $request->user(),
                $data['decision'] === 'approve',
                $data['reason'] ?? null,
                ownerCode: $data['owner_code'] ?? null,
            );
        } catch (DomainException $e) {
            // **ورسالةُ المبدأ الرباعيّ تُترجَم** — رمزٌ إنجليزيٌّ في
            // شاشةٍ عربيّةٍ يُوقف القارئَ ولا يقول ما يفعل.
            return back()->with('error', $e->getMessage() === 'FOUR_EYES_VIOLATION'
                ? 'لا يعتمد المرءُ طلباً فتحه ولا طلباً يخصّ حسابَه — يحسمه مراجعٌ آخر.'
                : $e->getMessage());
        }

        return back()->with('success', 'حُسم الطلب.');
    }

    /**
     * حالةُ هويّة حسابٍ واحد — **يُقرأ التاريخُ الذي كان يُجمَع ولا يُقرأ**.
     */
    public function identityState(Request $request, int $userId): JsonResponse
    {
        $subject = User::findOrFail($userId);
        try {
            app(\App\Services\Kyc\KycPrivacyService::class)
                ->assertReviewerAccess($subject, $request->user(), false);
        } catch (DomainException $e) {
            abort(403, $e->getMessage());
        }

        $this->pii->logAccess(
            actorUserId: (int) $request->user()->id,
            subjectType: 'user',
            subjectId: (int) $subject->id,
            fieldName: 'profile_identity_state',
            accessType: 'view',
            accessReason: 'عرض حالة صلاحية هوية العميل',
            requireRecorded: true,
        );

        return response()->json([
            'success' => true,
            'data' => $this->expiry->stateOf($subject),
            'errors' => (object) [], 'meta' => (object) [],
        ]);
    }
}
