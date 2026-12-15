<?php

use App\Http\Controllers\Admin\AccountRecoveryController;
use App\Http\Controllers\Admin\ReviewQueueController;
use App\Http\Middleware\PlatformPermissionMiddleware;
use App\Http\Controllers\Admin\AccountDossierPrintController;
use App\Http\Controllers\Admin\AdminAmlController;
use App\Http\Controllers\Admin\AdminCharityController;
use App\Http\Controllers\Admin\AdminSafePaymentController;
use App\Http\Controllers\Admin\AuditDecisionsController;
use App\Http\Controllers\Admin\LegalTermsController;
use App\Http\Controllers\Admin\SaherController;
use App\Http\Controllers\Admin\ControlCenterController;
use App\Http\Controllers\Admin\SaherAutoFixController;
use App\Http\Controllers\Admin\SaherRemediationController;
use App\Http\Controllers\Admin\ProfileChangeRequestController;
use App\Http\Controllers\Admin\MerchantVerificationAdminController;
use App\Http\Controllers\Admin\OperatorRolesController;
use App\Http\Controllers\Admin\OperatorWorkspaceController;
use App\Http\Controllers\Admin\OpsConsoleController;
use App\Http\Controllers\Admin\SecurityEventsController;
use App\Http\Controllers\Admin\SupervisionController;
use App\Http\Controllers\Admin\VerticalCenterController;
use App\Http\Controllers\Admin\ZoneManagementController;
use App\Http\Controllers\Api\V1\Auth\AccountOpeningBoundaryController;
use Illuminate\Support\Facades\Route;

/**
 * AMIAL-ADMIN-001 (v0.8)
 *
 * Admin routes لـ Amial features. تُدرج في bootstrap/app.php عبر:
 *
 *   Route::middleware(['web', 'admin'])
 *       ->prefix('admin/amial')
 *       ->name('admin.amial.')
 *       ->group(base_path('routes/admin/amial.php'));
 *
 * أو يدوياً في routes/web.php (داخل group admin الموجود):
 *
 *   Route::prefix('amial')->name('amial.')->group(base_path('routes/admin/amial.php'));
 */

// ============ Admin locale ============
// تفضيل واجهة خاص بجلسة الموظف؛ لا يغيّر بيانات أعمال ولا يحتاج صلاحية RBAC إضافية.
Route::post('/locale', function (\Illuminate\Http\Request $request) {
    $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
        'locale' => ['required', 'in:ar,en'],
    ]);
    if ($validator->fails()) {
        return response()->json([
            'success' => false,
            'code' => 'LOCALE_INVALID',
            'message' => 'اللغة المطلوبة غير مدعومة.',
        ], 422);
    }

    $locale = (string) $validator->validated()['locale'];
    session(['local' => $locale]);
    \Illuminate\Support\Facades\App::setLocale($locale);

    return back();
})->name('locale');

// ============ AMIAL CONTROL CENTER — centralized operational control ============
// Pages are read-only; only explicit actions can change a connected feature.
Route::prefix('control-center')->name('control-center.')->group(function () {
    $control = ControlCenterController::class;
    Route::get('/', [$control, 'home'])
        ->middleware('platform:platform.settings.manage')->name('home');
    Route::get('/quick', [$control, 'quick'])
        ->middleware('platform:platform.settings.manage')->name('quick');
    Route::get('/services', [$control, 'services'])
        ->middleware('platform:platform.settings.manage')->name('services');
    Route::get('/emergency', [$control, 'emergency'])
        ->middleware('platform:platform.settings.manage')->name('emergency');
    Route::post('/governance', [$control, 'changeGovernance'])
        ->middleware(['platform:platform.settings.update', 'throttle:6,1'])->name('governance.change');
    Route::post('/features/{key}', [$control, 'change'])
        ->where('key', '[a-z0-9_]+')
        ->middleware(['platform:platform.settings.update', 'throttle:12,1'])->name('features.change');
    Route::post('/approvals/{id}/cancel', [$control, 'cancel'])
        ->where('id', '[0-9]+')
        ->middleware(['platform:platform.settings.update', 'throttle:12,1'])->name('approvals.cancel');
    Route::post('/approvals/{id}', [$control, 'decide'])
        ->where('id', '[0-9]+')
        ->middleware(['platform:platform.control.approve', 'throttle:12,1'])->name('approvals.decide');
});

// ============ AMIAL RUNTIME SETTINGS — unified operational & mobile app control ============
Route::prefix('runtime-settings')->name('runtime-settings.')->group(function () {
    $rt = \App\Http\Controllers\Admin\RuntimeSettingsController::class;
    Route::get('/', [$rt, 'index'])
        ->middleware('platform:platform.settings.manage')->name('index');
    Route::post('/', [$rt, 'update'])
        ->middleware(['platform:platform.settings.update', 'throttle:20,1'])->name('update');
    Route::post('/test-alert', [$rt, 'testAlert'])
        ->middleware(['platform:platform.settings.update', 'throttle:10,1'])->name('test-alert');
});

// ============ Operator Workspace ============
// الصفحة الأم لكل موظف منصة. الصلاحيات الدقيقة لا تُمنح هنا؛
// OperatorWorkspaceController يرشّح البطاقات والطوابير حسب صلاحيات المستخدم.
Route::get('/workspace', [OperatorWorkspaceController::class, 'index'])
    ->name('workspace.index');

// ============ Zone Management ============
Route::prefix('zones')->name('zones.')->group(function () {
    Route::get('/', [ZoneManagementController::class, 'index'])
        ->middleware('platform:platform.zones.view')->name('index');
    Route::post('/update', [ZoneManagementController::class, 'update'])
        ->middleware('platform:platform.zones.policy.update')->name('update');
});

// ============ Legal Terms ============
Route::prefix('legal')->name('legal.')->middleware('platform:platform.settings.manage')->group(function () {
    Route::get('/', [LegalTermsController::class, 'webIndex'])->name('index');
    Route::get('/create', [LegalTermsController::class, 'webCreate'])->name('create');
    Route::post('/', [LegalTermsController::class, 'webStore'])->name('store');
    Route::get('/{id}', [LegalTermsController::class, 'webShow'])
        ->where('id', '[0-9]+')
        ->name('show');
});

// ============ Account Recovery ============
// القراءة متاحة للدعم لمتابعة حالة العميل، أمّا اعتماد/رفض استعادة الحساب
// فيغيّر وسيلة الدخول ويلغي الجلسات؛ لذلك له صلاحيتان حسّاستان مستقلتان.
Route::post('evidence-requests/{kind}/{reference}', [\App\Http\Controllers\Admin\EvidenceRequestController::class, 'store'])
    ->where(['kind' => 'withdraw', 'reference' => '[0-9]+'])
    ->middleware(['platform:platform.money.move', 'throttle:20,1'])->name('evidence.withdraw');
Route::post('recovery-evidence/{kind}/{reference}', [\App\Http\Controllers\Admin\EvidenceRequestController::class, 'store'])
    ->where(['kind' => 'recovery', 'reference' => '[A-Z0-9]{26}'])
    ->middleware(['platform:platform.recovery.approve', 'throttle:20,1'])->name('evidence.recovery');

Route::prefix('recovery')->name('recovery.')->group(function () {
    Route::get('/', [AccountRecoveryController::class, 'webIndex'])
        ->middleware('platform:platform.recovery.view')->name('index');
    Route::get('/{ulid}', [AccountRecoveryController::class, 'webShow'])
        ->where('ulid', '[A-Z0-9]{26}')
        ->middleware('platform:platform.recovery.view')
        ->name('show');
    Route::post('/{ulid}/approve', [AccountRecoveryController::class, 'webApprove'])
        ->where('ulid', '[A-Z0-9]{26}')
        ->middleware('platform:platform.recovery.approve')
        ->name('approve');
    Route::post('/{ulid}/reject', [AccountRecoveryController::class, 'webReject'])
        ->where('ulid', '[A-Z0-9]{26}')
        ->middleware('platform:platform.recovery.reject')
        ->name('reject');
});

// ============ Audit Decisions ============
// AMIAL-AUDIT-DETAIL-002 — القائمةُ والتفصيلُ والتصدير، وكلُّها قراءةٌ
// محضة تحت `platform.audit.view`: سجلُّ التدقيق لا يُعدَّل ولا يُحذف.
Route::middleware('platform:platform.audit.view')->group(function () {
    Route::get('/audit', [AuditDecisionsController::class, 'index'])->name('audit.index');
    Route::get('/audit/export.csv', [AuditDecisionsController::class, 'export'])->name('audit.export');
    Route::get('/audit/{id}.json', [AuditDecisionsController::class, 'show'])
        ->where('id', '[0-9]+')->name('audit.show');
});

// ============ Security Events ============
Route::get('/security-events', [SecurityEventsController::class, 'index'])
    ->middleware('platform:platform.security.act')->name('security-events.index');

// ============ AMIAL-SAFE-PAYMENT-001 (v1.1) — Disputes resolution ============
// حسمُ النزاع يحرّك مالَ الضمان (تحريرٌ للبائع أو ردٌّ للمشتري) — فلا يكفي
// دخولُ اللوحة: `platform.disputes.decide` كما في مسار التطبيق نفسه.
// وقراءةُ الضمانات وأدلّتها كشفُ معاملاتٍ: `platform.transactions.view` على المجموعة.
Route::prefix('safe-payments')->name('safe-payments.')->middleware(['amial.idempotency', 'platform:platform.transactions.view'])->group(function () {
    Route::get('/', [AdminSafePaymentController::class, 'index'])->name('index');
    // AMIAL-SAFEPAY-EVIDENCE-001 — قبل مسار {ulid} كي لا يبتلعه
    Route::get('/evidence/{id}/file', [AdminSafePaymentController::class, 'evidenceFile'])
        ->where('id', '[0-9]+')->name('evidence-file');
    Route::get('/{ulid}', [AdminSafePaymentController::class, 'show'])
        ->where('ulid', '[A-Z0-9]{26}')->name('show');
    Route::post('/{ulid}/release', [AdminSafePaymentController::class, 'resolveRelease'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.disputes.decide')->name('release');
    Route::post('/{ulid}/refund', [AdminSafePaymentController::class, 'resolveRefund'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.disputes.decide')->name('refund');
    Route::post('/{ulid}/partial-preview', [AdminSafePaymentController::class, 'previewPartial'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.disputes.decide')->name('partial-preview');
    Route::post('/{ulid}/partial', [AdminSafePaymentController::class, 'resolvePartial'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.disputes.decide')->name('partial');
});

// ============ AMIAL-DONATIONS-001 (v1.2) ============
// AMIAL-SURFACE-002 — لوحات الأنظمة اليتيمة الأربع
Route::prefix('surface')->name('surface.')->middleware('amial.idempotency')->group(function () {
    $sc = App\Http\Controllers\Admin\AdminSurfaceController::class;
    Route::get('/bill-providers', [$sc, 'billProviders'])
        ->middleware('platform:platform.audit.view')->name('bill-providers');
    Route::post('/bill-providers/{id}/configure', [$sc, 'configureBillProvider'])
        ->where('id', '[0-9]+')->middleware('platform:platform.settings.update')->name('bill-providers.configure');
    Route::post('/bill-providers/{id}/refresh', [$sc, 'refreshBillProvider'])
        ->where('id', '[0-9]+')->middleware('platform:platform.settings.update')->name('bill-providers.refresh');
    Route::post('/bill-providers/{id}/toggle', [$sc, 'toggleBillProvider'])
        ->where('id', '[0-9]+')->middleware('platform:platform.settings.update')->name('bill-providers.toggle');
    Route::post('/bill-providers/{id}/services/{serviceId?}', [$sc, 'saveBillServiceRouting'])
        ->where(['id' => '[0-9]+', 'serviceId' => '[0-9]+'])
        ->middleware('platform:platform.settings.update')->name('bill-providers.services.save');
    Route::get('/funds', [$sc, 'funds'])->middleware('platform:platform.transactions.view')->name('funds');
    Route::get('/funds/{id}', [$sc, 'fundDetail'])->where('id', '[0-9]+')
        ->middleware('platform:platform.transactions.view')->name('funds.detail');
    Route::post('/funds/{id}/status', [$sc, 'updateFundStatus'])->where('id', '[0-9]+')
        ->middleware('platform:platform.money.move')->name('funds.status');
    Route::get('/payment-requests', [$sc, 'paymentRequests'])->middleware('platform:platform.transactions.view')->name('payment-requests');
    Route::post('/payment-requests/{id}/cancel', [$sc, 'cancelPaymentRequest'])->where('id', '[0-9]+')
        ->middleware('platform:platform.money.move')->name('payment-requests.cancel');
    Route::get('/rbac', [$sc, 'rbac'])->middleware('platform:platform.settings.update')->name('rbac');
});

Route::prefix('charity')->name('charity.')
    ->middleware(['platform:platform.transactions.view', 'amial.idempotency'])
    ->group(function () {
    Route::view('/', 'admin-views.amial.charity.index')->name('page');
    Route::get('/dashboard', [AdminCharityController::class, 'dashboard'])->name('dashboard');

    Route::get('/organizations', [AdminCharityController::class, 'indexOrgs'])->name('orgs.index');
    Route::post('/organizations', [AdminCharityController::class, 'createOrg'])
        ->middleware('platform:platform.approvals.decide')->name('orgs.create');
    Route::get('/organizations/{ulid}', [AdminCharityController::class, 'showOrg'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.audit.view')->name('orgs.show');
    Route::post('/organizations/{ulid}/verify', [AdminCharityController::class, 'verifyOrg'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('orgs.verify');
    Route::post('/organizations/{ulid}/reject', [AdminCharityController::class, 'rejectOrg'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('orgs.reject');
    Route::post('/organizations/{ulid}/suspend', [AdminCharityController::class, 'suspendOrg'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('orgs.suspend');

    Route::get('/categories', [AdminCharityController::class, 'categories'])->name('categories');
    Route::post('/uploads', [AdminCharityController::class, 'uploadImage'])
        ->middleware('platform:platform.approvals.decide')->name('uploads');

    Route::get('/campaigns', [AdminCharityController::class, 'indexCampaigns'])->name('campaigns.index');
    Route::post('/organizations/{orgUlid}/campaigns', [AdminCharityController::class, 'createCampaign'])
        ->where('orgUlid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('campaigns.create');
    Route::post('/campaigns/{ulid}/submit', [AdminCharityController::class, 'submitCampaignDraft'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('campaigns.submit');
    Route::post('/campaigns/{ulid}/approve', [AdminCharityController::class, 'approveCampaign'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('campaigns.approve');
    Route::post('/campaigns/{ulid}/pause', [AdminCharityController::class, 'pauseCampaign'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('campaigns.pause');
    // AMIAL-OWNER-CONTROL-360 — دورة حياة كاملة: رفضٌ وإلغاءٌ وإغلاقٌ وأرشفة.
    Route::put('/campaigns/{ulid}', [AdminCharityController::class, 'updateCampaign'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('campaigns.update');
    Route::post('/campaigns/{ulid}/reject', [AdminCharityController::class, 'rejectCampaign'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('campaigns.reject');
    Route::post('/campaigns/{ulid}/reopen', [AdminCharityController::class, 'reopenCampaign'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('campaigns.reopen');
    Route::post('/campaigns/{ulid}/cancel', [AdminCharityController::class, 'cancelCampaign'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('campaigns.cancel');
    Route::post('/campaigns/{ulid}/close', [AdminCharityController::class, 'closeCampaign'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('campaigns.close');
    Route::post('/campaigns/{ulid}/archive', [AdminCharityController::class, 'archiveCampaign'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('campaigns.archive');
    Route::post('/campaigns/{ulid}/delete', [AdminCharityController::class, 'deleteCampaign'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.approvals.decide')->name('campaigns.delete');
    Route::get('/campaigns/{ulid}/donors', [AdminCharityController::class, 'campaignDonors'])
        ->where('ulid', '[A-Z0-9]{26}')
        ->middleware('platform:platform.audit.view')->name('campaigns.donors');
    Route::post('/donations/{ulid}/refund', [AdminCharityController::class, 'refundDonation'])
        ->where('ulid', '[A-Z0-9]{26}')
        ->middleware('platform:platform.money.move')->name('donations.refund');

    Route::get('/settlements', [AdminCharityController::class, 'indexSettlements'])->name('settlements.index');
    Route::get('/settlements/preview', [AdminCharityController::class, 'previewSettlement'])
        ->middleware('platform:platform.money.view')->name('settlements.preview');
    Route::post('/settlements/generate', [AdminCharityController::class, 'generateSettlement'])
        ->middleware('platform:platform.money.move')->name('settlements.generate');
    Route::post('/settlements/{ulid}/transferred', [AdminCharityController::class, 'markTransferred'])
        ->where('ulid', '[A-Z0-9]{26}')
        ->middleware('platform:platform.money.move')->name('settlements.transferred');
    Route::post('/settlements/{ulid}/payout', [AdminCharityController::class, 'payoutSettlement'])
        ->where('ulid', '[A-Z0-9]{26}')
        ->middleware('platform:platform.money.move')->name('settlements.payout');
});

// ============ AMIAL-AML-001 (v1.4) ============
Route::prefix('aml')->name('aml.')->group(function () {
    // AMIAL-AML-DOORS-002 — المحقّق يرى الملفات ويصنع مسودات التقرير،
    // أمّا تغيير قاعدة الرصد أو حالة حساب أو إرسال البلاغ التنظيمي فقرار
    // امتثال مستقلّ. لا يكفي audit.view لأيٍّ منهما.
    Route::middleware('platform:platform.aml.investigate')->group(function () {
        Route::get('/', [AdminAmlController::class, 'page'])->name('page');
        Route::get('/rules', [AdminAmlController::class, 'indexRules'])->name('rules.index');
        Route::get('/rules/{id}', [AdminAmlController::class, 'showRule'])->name('rules.show');
        Route::get('/flagged', [AdminAmlController::class, 'indexFlagged'])->name('flagged.index');
        Route::get('/flagged/{ulid}', [AdminAmlController::class, 'showFlagged'])
            ->where('ulid', '[A-Z0-9]{26}')->name('flagged.show');
        Route::get('/alerts', [AdminAmlController::class, 'indexAlerts'])->name('alerts.index');
        Route::post('/alerts/{ulid}/resolve', [AdminAmlController::class, 'resolveAlert'])
            ->where('ulid', '[A-Z0-9]{26}')->name('alerts.resolve');
        Route::get('/dashboard', [AdminAmlController::class, 'dashboard'])->name('dashboard');
        Route::get('/large-transactions', [AdminAmlController::class, 'largeTransactions'])->name('large.index');
        Route::get('/structuring', [AdminAmlController::class, 'structuring'])->name('structuring.index');
        Route::get('/sanctions', [AdminAmlController::class, 'sanctions'])->name('sanctions.index');
        Route::get('/investigations', [AdminAmlController::class, 'indexInvestigations'])->name('investigations.index');
        Route::post('/investigations', [AdminAmlController::class, 'openInvestigation'])->name('investigations.open');
        Route::get('/investigations/{id}', [AdminAmlController::class, 'showInvestigation'])
            ->where('id', '[0-9]+')->name('investigations.show');
        Route::post('/investigations/{id}/evidence', [AdminAmlController::class, 'investigationEvidence'])
            ->where('id', '[0-9]+')->name('investigations.evidence');
        Route::post('/investigations/{id}/str', [AdminAmlController::class, 'generateStr'])
            ->where('id', '[0-9]+')->name('investigations.str');
        Route::get('/reports', [AdminAmlController::class, 'indexReports'])->name('reports.index');
        Route::post('/reports/ctr', [AdminAmlController::class, 'generateCtr'])->name('reports.ctr');
        Route::get('/users/{userId}/profile', [AdminAmlController::class, 'showUserProfile'])
            ->where('userId', '[0-9]+')->name('users.profile');
    });

    Route::middleware('platform:platform.aml.decide')->group(function () {
        Route::post('/rules/{id}/toggle', [AdminAmlController::class, 'toggleRule'])->name('rules.toggle');
        Route::patch('/rules/{id}', [AdminAmlController::class, 'updateRule'])->name('rules.update');
        Route::post('/flagged/{ulid}/approve', [AdminAmlController::class, 'approveFlagged'])
            ->where('ulid', '[A-Z0-9]{26}')->name('flagged.approve');
        Route::post('/flagged/{ulid}/reject', [AdminAmlController::class, 'rejectFlagged'])
            ->where('ulid', '[A-Z0-9]{26}')->name('flagged.reject');
        Route::post('/sanctions/{id}/review', [AdminAmlController::class, 'reviewSanction'])
            ->where('id', '[0-9]+')->name('sanctions.review');
        Route::post('/investigations/{id}/action', [AdminAmlController::class, 'investigationAction'])
            ->where('id', '[0-9]+')->name('investigations.action');
        Route::post('/investigations/{id}/close', [AdminAmlController::class, 'closeInvestigation'])
            ->where('id', '[0-9]+')->name('investigations.close');
        Route::post('/investigations/{id}/reopen', [AdminAmlController::class, 'reopenInvestigation'])
            ->where('id', '[0-9]+')->name('investigations.reopen');
        Route::post('/reports/{id}/submit', [AdminAmlController::class, 'submitReport'])
            ->where('id', '[0-9]+')->name('reports.submit');
        Route::post('/users/{userId}/override', [AdminAmlController::class, 'setUserOverride'])
            ->where('userId', '[0-9]+')->name('users.override');
    });
});

// ============ AMIAL-CUSTOMER-CENTER-001 — مركز العملاء (الفصل ٠٢) ============
//
// شاشةٌ واحدة تُدار منها كلّ شؤون العميل — والوثيقة تشترط ذلك حرفياً:
// «دون الحاجة للانتقال بين أكثر من لوحة».
Route::prefix('customer')->name('customer.')->middleware('platform:platform.customers.view')
    ->group(function () {
        $cc = App\Http\Controllers\Admin\CustomerCenterController::class;

        Route::get('/', [$cc, 'page'])->name('page');
        Route::get('/dashboard', [$cc, 'dashboard'])
            ->middleware('platform:platform.audit.view')->name('dashboard');
        Route::get('/search', [$cc, 'search'])->middleware('throttle:60,1')->name('search');

        // AMIAL-CUSTOMER-CENTER-OPS-001 — الطوابير العامة داخل المركز نفسه.
        Route::get('/ops/kyc', [$cc, 'operationsKyc'])
            ->middleware('platform:platform.customers.kyc.view')->name('ops.kyc');
        Route::get('/ops/changes', [$cc, 'operationsChanges'])
            ->middleware('platform:platform.customers.kyc.view')->name('ops.changes');
        Route::get('/ops/systems', [$cc, 'operationsSystems'])
            ->middleware('platform:platform.audit.view')->name('ops.systems');

        Route::get('/{id}/tab/{tab}', [$cc, 'tab'])
            ->where(['id' => '[0-9]+', 'tab' => '[a-z]+'])->name('tab');
        Route::post('/{id}/action', [$cc, 'act'])->where('id', '[0-9]+')
            ->middleware('amial.idempotency')->name('action');
    });


// ملفات تسجيل الموظف والنماذج الورقية: بوابتان منفصلتان للقراءة والكتابة؛
// ولا توجد هنا صلاحية اعتماد KYC أو فتح محفظة.
Route::prefix('registration-dossiers')->name('registration-dossiers.')->group(function () {
    $rd = App\Http\Controllers\Admin\RegistrationDossierController::class;
    Route::get('/', [$rd, 'page'])->middleware('platform:platform.registrations.view')->name('page');
    Route::get('/index', [$rd, 'index'])->middleware('platform:platform.registrations.view')->name('index');
    Route::post('/', [$rd, 'store'])->middleware('platform:platform.registrations.create')->name('store');
    Route::get('/{reference}', [$rd, 'show'])->middleware('platform:platform.registrations.view')->name('show');
    Route::get('/{reference}/pdf', [$rd, 'pdf'])->middleware('platform:platform.registrations.view')->name('pdf');
    Route::get('/{reference}/paper', [$rd, 'paper'])->middleware('platform:platform.registrations.view')->name('paper');
});

// ============ AMIAL-FUEL-VERTICAL-001 — مركز محطات الوقود (المرحلة ٩) ============
//
// **رقابةٌ لا إدارة**: تُرى المحطّاتُ وخزّاناتُها وفروقاتُها، ولا يُدار
// موظّفوها ولا تُعتمد أسعارُها — ذاك للتاجر. والصلاحيّة `platform.audit.view`
// لأنّ قراءةَ فروقات المخزون من جنس التدقيق.
Route::prefix('fuel')->name('fuel.')->middleware('platform:platform.audit.view')
    ->group(function () {
        $fc = App\Http\Controllers\Admin\FuelCenterController::class;

        Route::get('/', [$fc, 'page'])->name('page');
        Route::get('/stations', [$fc, 'stations'])->name('stations');
        Route::get('/stations/{id}', [$fc, 'station'])
            ->where('id', '[0-9]+')->name('station');
        Route::get('/open-variances', [$fc, 'openVariances'])->name('open-variances');
    });

// ============ AMIAL-MERCHANT-CENTER-001 — مركز التاجر (٣٦٠°) ============
//
// **أميال منصّة مالية لا ERP للتاجر.** فلا أصناف ولا مخزون ولا موردين
// هنا — إلّا بإذن اطّلاع مؤقّت بسبب مكتوب وأجل، ويُسجَّل.
//
// ══════════════════════════════════════════════════════════════════════
// **وصلاحيّاتُ فريق أميال نفسِه مقسومةٌ هنا** — AMIAL-OPERATOR-RBAC-003.
//
// «لا يجوز أن يستطيع كلّ موظّف في أميال رؤية كلّ شيء.» وكان المركزُ
// كلُّه على صلاحيّتين: `customers.view` لكلّ قراءة و`audit.view` لكلّ
// ما يمسّ المال. فصار:
//
//   دعم العملاء  → الملفّ · حالة الحساب · التذاكر · العمليّات الأساسيّة
//   المالية      → الأرصدة · كشف الحساب · التسويات · العمولات
//   المخاطر      → الإشارات · الأجهزة · التدقيق · التجميد الأمنيّ
//   الامتثال     → التوثيق · الوثائق · المراجعات · القيود
//   مدير النظام  → الكلّ — ومعه وحدَه تغييرُ الباقات
//
// **وصلاحيّةُ كلّ مسارٍ هنا هي نفسُها المكتوبة في
// `MerchantCenterService::SECTIONS`** — ولو اختلفتا لظهر تبويبٌ لا
// يُفتح، أو انفتح مسارٌ بلا تبويب. يمنعهما حارسٌ في المجموعة.
Route::prefix('merchant-center')->name('merchant-center.')->group(function () {
    $mc = App\Http\Controllers\Admin\MerchantCenterController::class;

    // القاعدة: من يرى ملفّ عميلٍ يرى ملفّ تاجر — وهي أدنى بوّابة.
    Route::middleware('platform:platform.customers.view')->group(function () use ($mc) {
        Route::get('/{id}', [$mc, 'page'])->where('id', '[0-9]+')->name('page');
        Route::get('/{id}/overview', [$mc, 'overview'])->where('id', '[0-9]+')->name('overview');
        Route::get('/{id}/operations', [$mc, 'operations'])->where('id', '[0-9]+')->name('operations');
        Route::get('/{id}/operations/{type}', [$mc, 'operationsOfType'])
            ->where(['id' => '[0-9]+', 'type' => '[a-z_]+'])->name('operations.type');
        Route::get('/{id}/staff', [$mc, 'staff'])->where('id', '[0-9]+')->name('staff');
        Route::get('/{id}/support', [$mc, 'support'])->where('id', '[0-9]+')->name('support');
        Route::get('/{id}/subscription', [$mc, 'subscription'])->where('id', '[0-9]+')->name('subscription');
        Route::post('/{id}/note', [$mc, 'addNote'])
            ->middleware('platform:platform.customers.notes.create')
            ->where('id', '[0-9]+')->name('note');
    });

    // ── المال: لفريق المالية ومدير النظام وحدهما ──
    // «Customer Support لا يستطيع: تعديل التسويات · تعديل الأرصدة ·
    //  تغيير العمولات» — وقراءتُها كذلك ليست من عمله.
    Route::middleware('platform:platform.merchants.money')->group(function () use ($mc) {
        Route::get('/{id}/money', [$mc, 'money'])->where('id', '[0-9]+')->name('money');
        Route::get('/{id}/statement', [$mc, 'statement'])->where('id', '[0-9]+')->name('statement');
        Route::get('/{id}/settlements', [$mc, 'settlements'])->where('id', '[0-9]+')->name('settlements');
    });

    // ── المخاطر والأجهزة: لفريق المخاطر ──
    Route::middleware('platform:platform.merchants.risk')->group(function () use ($mc) {
        Route::get('/{id}/risk', [$mc, 'risk'])->where('id', '[0-9]+')->name('risk');
        Route::get('/{id}/devices', [$mc, 'devices'])->where('id', '[0-9]+')->name('devices');
        // AMIAL-RISK-TIER-DOOR-001 — `risk.tier` كان مُعلَناً في
        // `MerchantAdminAction::ACTIONS` بلا مسارٍ يفعله.
        Route::post('/{id}/risk-tier', [$mc, 'setRiskTier'])
            ->where('id', '[0-9]+')->name('risk.tier');
    });

    // ── الامتثال والتوثيق: لفريق الامتثال ──
    // «ولا أريد أن يكون هذا مختلطاً مع الاشتراكات.»
    Route::middleware('platform:platform.merchants.compliance')->group(function () use ($mc) {
        Route::get('/{id}/compliance', [$mc, 'compliance'])->where('id', '[0-9]+')->name('compliance');
    });

    // ── سجلّ التدقيق: للمخاطر والامتثال والإشراف ──
    Route::middleware('platform:platform.audit.view')->group(function () use ($mc) {
        Route::get('/{id}/audit', [$mc, 'auditTrail'])->where('id', '[0-9]+')->name('audit');
    });

    // ── إذن الاطّلاع التشغيليّ: البابُ الوحيد إلى تفاصيل التاجر ──
    // ولا يملكه الدعم ولا المالية: فتحُ ERP التاجر قرارُ تحقيقٍ لا خدمة.
    Route::middleware('platform:platform.merchants.investigate')->group(function () use ($mc) {
        Route::get('/{id}/operational-detail', [$mc, 'operationalDetail'])
            ->where('id', '[0-9]+')->name('operational-detail');
        Route::post('/{id}/access', [$mc, 'grantAccess'])->where('id', '[0-9]+')->name('access.grant');
        Route::delete('/{id}/access/{grantId}', [$mc, 'revokeAccess'])
            ->where(['id' => '[0-9]+', 'grantId' => '[0-9]+'])->name('access.revoke');
    });

    // ── التذاكر: عملُ الدعم ──
    Route::middleware('platform:platform.tickets.manage')->group(function () use ($mc) {
        Route::post('/{id}/ticket', [$mc, 'openTicket'])->where('id', '[0-9]+')->name('ticket');
    });

    // الأفعال الأمنيّة — «Risk يستطيع: التجميد الأمني»
    Route::middleware('platform:platform.customers.freeze')->group(function () use ($mc) {
        Route::post('/{id}/freeze', [$mc, 'toggleFreeze'])->where('id', '[0-9]+')->name('freeze');
        Route::post('/{id}/revoke-sessions', [$mc, 'revokeSessions'])
            ->where('id', '[0-9]+')->name('sessions.revoke');
        Route::post('/{id}/devices/{deviceId}/toggle', [$mc, 'toggleDevice'])
            ->where(['id' => '[0-9]+', 'deviceId' => '[0-9]+'])->name('device.toggle');
        Route::post('/{id}/staff/{posId}/disable', [$mc, 'disableStaff'])
            ->where(['id' => '[0-9]+', 'posId' => '[0-9]+'])->name('staff.disable');
    });

    Route::middleware('platform:platform.settings.manage')->group(function () use ($mc) {
        Route::post('/{id}/plan', [$mc, 'changePlan'])->where('id', '[0-9]+')->name('plan');
    });
});

// ============ AMIAL-ENTITLEMENTS-001 — مركز الباقات والقدرات ============
//
// **التسعيرُ يُجرَّب أكثر من مرّة في الشهور الأولى**، وكلُّ تجربةٍ بنشرةٍ
// تعني أنّك لن تجرّب. فالمصفوفةُ تُحرَّر من هنا وتُخزَّن فوق افتراضيّ
// الشيفرة. والصلاحيّة `platform.settings.manage` — تغييرُ ما يُباع قرارُ
// إدارةٍ لا قراءةُ تدقيق.
Route::prefix('entitlements')->name('entitlements.')
    ->middleware('platform:platform.settings.manage')
    ->group(function () {
        $ec = App\Http\Controllers\Admin\EntitlementCenterController::class;

        Route::get('/', [$ec, 'page'])->name('page');
        Route::get('/matrix', [$ec, 'matrix'])->name('matrix');
        Route::post('/matrix', [$ec, 'setCell'])->name('matrix.set');
        Route::delete('/matrix', [$ec, 'resetCell'])->name('matrix.reset');
        Route::get('/health', [$ec, 'health'])->name('health');

        Route::get('/merchants/{id}', [$ec, 'merchant'])
            ->where('id', '[0-9]+')->name('merchant');
        Route::post('/merchants/{id}/override', [$ec, 'setOverride'])
            ->where('id', '[0-9]+')->name('merchant.override');
        Route::delete('/merchants/{id}/override/{overrideId}', [$ec, 'removeOverride'])
            ->where(['id' => '[0-9]+', 'overrideId' => '[0-9]+'])->name('merchant.override.remove');
    });

// ============ AMIAL-VERTICAL-COMPOSE-001 — مركز قطاعات التجار ============
// إنشاء قطاع أو تعديل ما تفتحه باقاته يغيّر عرض المنتج، لذلك يبقى مع
// إدارة الباقات خلف صلاحية إدارة الإعدادات نفسها.
Route::prefix('verticals')->name('verticals.')
    ->middleware('platform:platform.settings.manage')
    ->group(function () {
        $vc = VerticalCenterController::class;

        Route::get('/', [$vc, 'page'])->name('page');
        Route::get('/list', [$vc, 'index'])->name('list');
        Route::post('/', [$vc, 'store'])->name('store');
        Route::post('/{code}', [$vc, 'update'])
            ->where('code', '[a-z][a-z0-9_]{2,39}')->name('update');
        Route::post('/{code}/toggle', [$vc, 'toggle'])
            ->where('code', '[a-z][a-z0-9_]{2,39}')->name('toggle');
        Route::delete('/{code}', [$vc, 'destroy'])
            ->where('code', '[a-z][a-z0-9_]{2,39}')->name('destroy');
    });

// ============ AMIAL-RETAIL-VERTICAL-001 · المرحلة ١١ — مركز التجزئة ============
//
// رقابةٌ لا إدارة: لا تعتمد اللوحةُ جردَ تاجرٍ ولا هالكَه — ذاك له.
// والصلاحيّة `platform.audit.view` لأنّ قراءة المخزون السالب وفروق الجرد
// من جنس التدقيق.
Route::prefix('retail')->name('retail.')->middleware('platform:platform.audit.view')
    ->group(function () {
        $rc = App\Http\Controllers\Admin\RetailCenterController::class;

        Route::get('/', [$rc, 'page'])->name('page');
        Route::get('/overview', [$rc, 'overview'])->name('overview');
        Route::get('/merchants', [$rc, 'merchants'])->name('merchants');
        Route::get('/merchants/{id}', [$rc, 'merchant'])
            ->where('id', '[0-9]+')->name('merchant');
        Route::get('/negative-stock', [$rc, 'negativeStock'])->name('negative-stock');
        Route::get('/stuck-transfers', [$rc, 'stuckTransfers'])->name('stuck-transfers');
    });

// ============ AMIAL-LEDGER-CENTER-001 — مركز الدفتر (الفصل ١٧) ============
//
// الصلاحية `platform.audit.view`: قراءة الدفتر اطّلاعٌ على حركة المال كلّها،
// وهي من جنس التدقيق لا من جنس خدمة العملاء.
Route::prefix('ledger')->name('ledger.')->middleware('platform:platform.audit.view')
    ->group(function () {
        $lc = App\Http\Controllers\Admin\LedgerCenterController::class;

        Route::get('/', [$lc, 'page'])->name('page');
        Route::get('/trial-balance', [$lc, 'trialBalance'])->name('trial-balance');
        Route::get('/accounts', [$lc, 'accounts'])->name('accounts');
        Route::get('/accounts/{id}/statement', [$lc, 'statement'])
            ->where('id', '[0-9]+')->name('statement');
        Route::post('/reconciliation/run', [$lc, 'runReconciliation'])
            ->middleware(['platform:platform.ops.retry', 'throttle:2,10'])->name('reconciliation.run');
        Route::get('/reconciliation', [$lc, 'reconciliation'])->name('reconciliation');
        // تبويبا حالات المطابقة وتغطية التدفقات يستدعيهما قالب مركز الدفتر بالفعل.
        Route::get('/reconciliation-cases', [$lc, 'reconciliationCases'])->name('reconciliation-cases');
        Route::get('/flow-coverage', [$lc, 'flowCoverage'])->name('flow-coverage');
        Route::get('/entries', [$lc, 'entries'])->name('entries');
        // AMIAL-RECON-NIGHTLY-001: تاريخُ المصالحات — القاعدة ١٢.
        Route::get('/reconciliation-runs', [$lc, 'reconciliationRuns'])->name('reconciliation-runs');
    });

// ============ AMIAL-OTP-CENTER-001 — مركز التحقّق ============
//
// الصلاحيّة `platform.settings.update`: فتحُ بابِ تحقّقٍ أو إقفالُه ضبطُ
// منصّةٍ لا خدمةُ عملاء — وموظّفُ الدعم لا يملكها.
// AMIAL-CATALOG-001 — مركز كتالوج المنتجات (مفتوحٌ بمراجعة).
// الصلاحيّة `platform.settings.update`: هذا ضبطُ بياناتٍ مرجعيّة لا
// حركةُ مال — فلا تُطلب صلاحيّةُ المال ولا تُترك بلا حارس.
Route::prefix('catalog')->name('catalog.')->middleware('platform:platform.settings.update')
    ->group(function () {
        $cc = App\Http\Controllers\Admin\ProductCatalogCenterController::class;
        Route::get('/', [$cc, 'page'])->name('page');
        Route::get('/stats', [$cc, 'stats'])->name('stats');
        Route::get('/rows', [$cc, 'rows'])->name('rows');
        Route::get('/export', [$cc, 'export'])->name('export');
        Route::post('/', [$cc, 'store'])->name('store');
        Route::post('/import', [$cc, 'import'])->name('import');
        // AMIAL-CATALOG-IMAGE-001 — القالب ينادي هذا الاسم عند رفع صورة المنتج.
        // غيابه يُسقط صفحة الكتالوج عند التصيير قبل أن يضغط المستخدم شيئاً.
        Route::post('/images', [$cc, 'uploadImage'])->name('images');
        Route::get('/{id}', [$cc, 'show'])->where('id', '[0-9]+')->name('show');
        Route::post('/{id}/review', [$cc, 'review'])->where('id', '[0-9]+')->name('review');
    });

// AMIAL-WA-LIMIT-001 — سقفُ المال عبر بوت واتساب.
// الصلاحيّة `platform.money.move`: رفعُ السقف يُحرّك مالاً بالوكالة —
// لا يُحرّكه بنفسه، لكنّه يسمح بحركةٍ كانت ممنوعة.
Route::prefix('whatsapp')->name('whatsapp.')->middleware('platform:platform.settings.update')
    ->group(function () {
        $wl = App\Http\Controllers\Admin\WhatsappLimitController::class;
        Route::get('/limits', [$wl, 'page'])->name('limits.page');
        Route::get('/limits/show', [$wl, 'show'])->name('limits.show');
        Route::post('/limits', [$wl, 'save'])->name('limits.save');
    });


// ============ AMIAL-MULTI-CURRENCY-002 — أسعار الصرف ============
Route::prefix('fx')->name('fx.')->group(function () {
    $fx = App\Http\Controllers\Admin\FxRateController::class;
    Route::middleware('platform:platform.money.view')->group(function () use ($fx) {
        Route::get('/rates', [$fx, 'page'])->name('rates.page');
        Route::get('/rates/show', [$fx, 'show'])->name('rates.show');
    });
    Route::middleware('platform:platform.money.move')
        ->post('/rates', [$fx, 'save'])->name('rates.save');
});

// AMIAL-MERCHANT-PAY-002 — مركز فواتير التجّار.
// يُقرأ من `payment_requests` نفسِه الذي يكتب فيه التطبيق — جذرٌ واحدٌ
// يُقرأ من زاويتين، لا حقيقتان تفترقان.
Route::prefix('invoices')->name('invoices.')->group(function () {
        $ic = App\Http\Controllers\Admin\MerchantInvoiceCenterController::class;
        Route::middleware('platform:platform.money.view')->group(function () use ($ic) {
            Route::get('/', [$ic, 'page'])->name('page');
            Route::get('/stats', [$ic, 'stats'])->name('stats');
            Route::get('/rows', [$ic, 'rows'])->name('rows');
            Route::get('/export', [$ic, 'export'])->name('export');
            Route::get('/{id}', [$ic, 'show'])->where('id', '[0-9]+')->name('show');
        });
        Route::post('/{id}/cancel', [$ic, 'cancel'])->where('id', '[0-9]+')
            ->middleware('platform:platform.money.move')->name('cancel');
    });

Route::prefix('messaging')->name('messaging.')->middleware('platform:platform.settings.update')
    ->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\MessagingCenterController::class, 'page'])->name('page');
        Route::get('/stats', [App\Http\Controllers\Admin\MessagingCenterController::class, 'stats'])->name('stats');
    });

Route::prefix('otp')->name('otp.')->middleware('platform:platform.settings.update')
    ->group(function () {
        $oc = App\Http\Controllers\Admin\OtpCenterController::class;

        Route::get('/', [$oc, 'page'])->name('page');
        Route::get('/stats', [$oc, 'stats'])->name('stats');
        Route::get('/numbers', [$oc, 'numbers'])->name('numbers');
        Route::get('/export', [$oc, 'export'])->name('export');

        Route::post('/numbers', [$oc, 'store'])->name('numbers.store');
        Route::post('/numbers/{id}/toggle', [$oc, 'toggle'])->where('id', '[0-9]+')->name('numbers.toggle');
        Route::post('/close-door', [$oc, 'closeDoor'])->name('close-door');
        Route::post('/test-send', [$oc, 'testSend'])->name('test-send');

        Route::get('/gateways', [$oc, 'gatewayConfig'])->name('gateways');
        Route::post('/providers/{channel}/{key}', [$oc, 'updateProvider'])
            ->where(['channel' => 'sms|whatsapp', 'key' => '[a-z0-9_]+'])
            ->name('providers.update');
        Route::post('/policy', [$oc, 'updatePolicy'])->name('policy.update');
    });

// ============ AMIAL-SETTLEMENT-PANEL-001 — تسويات الشركاء ============
//
// غير `settlements` أدناه: تلك تسويات الوكلاء (`AgentSettlement`). هذه
// تسويات الشركاء (`Settlement`) — وعليها بُنيت الموافقة المزدوجة، وكان
// سطحها الوحيد الـAPI فبقي الضابط بلا شاشة تُظهره.
// مستحقات التجار: قراءة الطابور بسلطة المال، القرار منفصل عن صرف النقد.
Route::prefix('merchant-payouts')->name('merchant-payouts.')->middleware('amial.idempotency')->group(function () {
    $mp = \App\Http\Controllers\Admin\AdminMerchantPayoutController::class;
    Route::get('/', [$mp, 'index'])->middleware('platform:platform.merchants.money')->name('index');
    Route::post('/{ulid}/approve', [$mp, 'approve'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.settlements.decide')->name('approve');
    Route::post('/{ulid}/reject', [$mp, 'reject'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.settlements.decide')->name('reject');
    Route::post('/{ulid}/mark-paid', [$mp, 'markPaid'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware('platform:platform.money.move')->name('mark-paid');
});

Route::prefix('partner-settlements')->name('partner-settlements.')->middleware('amial.idempotency')->group(function () {
    $st = App\Http\Controllers\Api\V1\Amial\SettlementController::class;

    Route::middleware('platform:platform.money.view')->group(function () use ($st) {
        Route::get('/', [$st, 'page'])->name('page');
        Route::get('/list', [$st, 'index'])->name('list');
        Route::get('/dashboard', [$st, 'dashboard'])->name('dashboard');
        Route::get('/{id}', [$st, 'show'])->where('id', '[0-9]+')->name('show');
    });
    Route::middleware('platform:platform.settlements.decide')->group(function () use ($st) {
        Route::post('/{id}/submit', [$st, 'submit'])->where('id', '[0-9]+')->name('submit');
        Route::post('/{id}/approve', [$st, 'approve'])->where('id', '[0-9]+')->name('approve');
        Route::post('/{id}/reject', [$st, 'reject'])->where('id', '[0-9]+')->name('reject');
        Route::post('/{id}/process', [$st, 'process'])->where('id', '[0-9]+')->name('process');
        Route::post('/{id}/complete', [$st, 'complete'])->where('id', '[0-9]+')->name('complete');
        Route::post('/{id}/cancel', [$st, 'cancel'])->where('id', '[0-9]+')->name('cancel');
    });
});

// ============ AMIAL-KYC-PANEL-001 — مراجعة مستندات الهوية ============
//
// كانت هذه النقاط مسجَّلة على سطح الـAPI وحده، فبقي المستند يصل بلا مراجع.
// الصلاحية هي `platform.customers.freeze` نفسها المستعملة في الـAPI: اعتماد
// هويّة يفتح حدوداً مالية أعلى، فهو من جنس القرارات التي تمسّ حساب العميل.
Route::prefix('kyc')->name('kyc.')->group(function () {
    $kyc = App\Http\Controllers\Api\V1\Amial\KycDocumentController::class;

    // AMIAL-KYC-ONE-CENTER-001 — كل مراجعة تبدأ من ملف واحد؛ الأفعال القديمة محفوظة ومحروسة.
    $center = App\Http\Controllers\Admin\UnifiedVerificationCenterController::class;
    Route::get('/', [$center, 'page'])->middleware('platform:platform.customers.kyc.view')->name('page');
    Route::get('/center/queue', [$center, 'queue'])->middleware('platform:platform.customers.kyc.view')->name('center.queue');
    Route::get('/center/accounts/{id}', [$center, 'account'])->where('id', '[0-9]+')
        ->middleware('platform:platform.customers.kyc.view')->name('center.account');
    Route::post('/center/accounts/{id}/decision', [$center, 'decide'])->where('id', '[0-9]+')
        ->middleware(['platform:platform.customers.kyc.view', 'platform:platform.approvals.decide', 'amial.idempotency'])
        ->name('center.decision');
    Route::post('/center/accounts/{id}/merchant-verification', [$center, 'decideMerchant'])->where('id', '[0-9]+')
        ->middleware(['platform:platform.customers.kyc.view', 'platform:platform.merchants.compliance', 'platform:platform.approvals.decide', 'amial.idempotency'])
        ->name('center.merchant-decision');
    Route::post('/center/accounts/{id}/agent-operating-profile', [$center, 'decideAgent'])->where('id', '[0-9]+')
        ->middleware(['platform:platform.customers.kyc.view', 'platform:platform.customers.freeze', 'platform:platform.approvals.decide', 'amial.idempotency'])
        ->name('center.agent-decision');
    Route::get('/center/accounts/{id}/merchant-documents/{type}', [$center, 'merchantDocument'])
        ->where(['id' => '[0-9]+', 'type' => 'id_card_front|id_card_back|commercial_register|store_photo|address_proof|profession_license|optional_document'])
        ->middleware(['platform:platform.customers.kyc.view', 'platform:platform.merchants.compliance'])
        ->name('center.merchant-document');
    // المساعد الذكي استشاري: يُشغّله المراجع المخوّل يدوياً فقط.
    $ai = App\Http\Controllers\Admin\KycAiReviewController::class;
    Route::get('/center/accounts/{id}/ai', [$ai, 'latest'])->where('id', '[0-9]+')
        ->middleware(['platform:platform.customers.kyc.view', 'platform:platform.customers.freeze'])
        ->name('center.ai.latest');
    Route::post('/center/accounts/{id}/ai', [$ai, 'run'])->where('id', '[0-9]+')
        ->middleware(['platform:platform.customers.kyc.view', 'platform:platform.customers.freeze', 'throttle:3,1'])
        ->name('center.ai.run');
    // باب قديم للتوافق فقط، لا يظهر ضمن التنقّل اليومي.
    Route::get('/classic', [$kyc, 'page'])->middleware('platform:platform.customers.kyc.view')->name('classic');
    Route::get('/queue', [$kyc, 'queue'])->middleware('platform:platform.customers.kyc.view')->name('queue');

    // القرار النهائي منفصل عن اعتماد المستند المفرد؛ مسار المركز أعلاه هو
    // المدخل اليومي، والمساران التاليان لتوافق الواجهات القديمة فقط.
    Route::get('/activation-queue', [$kyc, 'activationQueue'])
        ->middleware('platform:platform.customers.kyc.view')
        ->name('activation-queue');
    Route::post('/users/{id}/activate', [$kyc, 'activateAccount'])
        ->where('id', '[0-9]+')
        ->middleware(['platform:platform.customers.kyc.view', 'platform:platform.approvals.decide', 'amial.idempotency'])
        ->name('activate');

    Route::get('/documents/{id}/file', [$kyc, 'file'])
        ->where('id', '[0-9]+')->middleware('platform:platform.customers.kyc.view')->name('file');
    // AMIAL-KYC-OCR-001 — الحقول المستخرَجة وإقرارها
    Route::get('/documents/{id}/ocr', [$kyc, 'ocr'])
        ->where('id', '[0-9]+')->middleware('platform:platform.customers.kyc.view')->name('ocr');
    Route::post('/documents/{id}/fields', [$kyc, 'confirmFields'])
        ->where('id', '[0-9]+')->middleware(['platform:platform.customers.freeze', 'platform:platform.customers.kyc.view', 'amial.idempotency'])->name('fields');
    Route::post('/documents/{id}/reread', [$kyc, 'reread'])
        ->where('id', '[0-9]+')->middleware(['platform:platform.customers.freeze', 'platform:platform.customers.kyc.view', 'amial.idempotency'])->name('reread');

    Route::post('/documents/{id}/approve', [$kyc, 'approve'])
        ->where('id', '[0-9]+')->middleware(['platform:platform.customers.freeze', 'platform:platform.customers.kyc.view', 'amial.idempotency'])->name('approve');
    Route::post('/documents/{id}/reject', [$kyc, 'reject'])
        ->where('id', '[0-9]+')->middleware(['platform:platform.customers.freeze', 'platform:platform.customers.kyc.view', 'amial.idempotency'])->name('reject');

    // AMIAL-PROFILE-CHANGE-003 — الدعم يفتح الطلب، صاحب الحساب يملؤه،
    // ومراجع آخر يحسمه. لا تعديل مباشر للهوية من لوحة الإدارة.
    Route::prefix('changes')->name('changes.')->group(function () {
        Route::get('/', [ProfileChangeRequestController::class, 'page'])
            ->middleware('platform:platform.customers.kyc.view')->name('page');
        Route::post('/open', [ProfileChangeRequestController::class, 'open'])
            ->middleware('platform:platform.customers.kyc.request')->name('open');
        Route::post('/{id}/decide', [ProfileChangeRequestController::class, 'decide'])
            ->where('id', '[0-9]+')
            ->middleware(['platform:platform.customers.kyc.view', 'platform:platform.approvals.decide'])->name('decide');
        Route::get('/users/{userId}/identity-state', [ProfileChangeRequestController::class, 'identityState'])
            ->where('userId', '[0-9]+')
            ->middleware('platform:platform.customers.kyc.view')->name('identity-state');
    });
});

// ============ AMIAL-2FA-001 (v1.8) ============
Route::prefix('2fa')->name('2fa.')->group(function () {
    // AMIAL-2FA-DOOR-001 — الشاشةُ التي لم تكن: خمسُ نقاطٍ تعمل بلا مدخل.
    Route::get('/', [App\Http\Controllers\Admin\Admin2FAController::class, 'page'])->name('page');
    Route::get('/status', [App\Http\Controllers\Admin\Admin2FAController::class, 'status'])->name('status');
    Route::post('/setup', [App\Http\Controllers\Admin\Admin2FAController::class, 'setup'])->name('setup');
    Route::post('/confirm', [App\Http\Controllers\Admin\Admin2FAController::class, 'confirm'])->name('confirm');
    Route::post('/disable', [App\Http\Controllers\Admin\Admin2FAController::class, 'disable'])->name('disable');
    Route::post('/regenerate-recovery-codes', [App\Http\Controllers\Admin\Admin2FAController::class, 'regenerateRecoveryCodes'])->name('regenerate');
});

// ============ AMIAL-ZONE-ASSIGN-001 (v2.0) ============
Route::prefix('zone')->name('zone.')->group(function () {
    Route::post('/assign', [App\Http\Controllers\Admin\AdminZoneController::class, 'assign'])
        ->middleware('platform:platform.zones.override')->name('assign');
    Route::post('/assign-from-kyc', [App\Http\Controllers\Admin\AdminZoneController::class, 'assignFromKyc'])
        ->middleware('platform:platform.zones.assign')->name('assign-kyc');
    Route::get('/logs/{userId}', [App\Http\Controllers\Admin\AdminZoneController::class, 'logs'])
        ->middleware('platform:platform.zones.audit.view')->name('logs');
    Route::get('/stats', [App\Http\Controllers\Admin\AdminZoneController::class, 'stats'])
        ->middleware('platform:platform.zones.view')->name('stats');
});

// ============ AMIAL-AGENT-NETWORK-001 (v2.4) ============
//
// AMIAL-AGENT-NETWORK-DOOR-001 — **كانت بلا صلاحيّةٍ إطلاقاً.**
//
// خمسةُ مساراتٍ مسجَّلةٌ منذ v2.4 بلا `platform:` واحد: فأيُّ حسابِ
// إدارة — موظّفُ دعمٍ أو صيانة — يعتمد وكيلاً فيفتح له الشبّاك، أو
// يُوقفه فيُغلق شبّاكه، أو يرفع حدَّه اليوميّ. وكلُّها قراراتُ مالٍ
// ومخاطر.
//
// ولم يظهر ذلك لأنّ **لا شاشةَ تناديها**: مبنيٌّ ولا يُوصل إليه —
// فالثغرةُ نامت مع الميزة. والآن وقد صار لها زرٌّ، صار لها حارس.
//
// والقراءةُ بـ`customers.view`، والقرارُ بـ`customers.freeze`: اعتمادُ
// وكيلٍ وإيقافُه من جنس فتح الحساب وإغلاقه. والحدودُ بـ`money.move`:
// رفعُ حدّ الإيداع اليوميّ يزيد ما يمرّ من مالٍ في اليوم.
Route::prefix('agents')->name('agents.')->group(function () {
    $anc = App\Http\Controllers\Admin\AdminAgentNetworkController::class;

    Route::middleware('platform:platform.customers.view')->group(function () use ($anc) {
        Route::get('/', [$anc, 'index'])->name('index');
        Route::get('/network-stats', [$anc, 'networkStats'])->name('network-stats');
    });

    Route::middleware('platform:platform.customers.freeze')->group(function () use ($anc) {
        Route::post('/{userId}/approve', [$anc, 'approve'])->name('approve');
        Route::post('/{userId}/suspend', [$anc, 'suspend'])->name('suspend');
    });

    Route::middleware('platform:platform.money.move')
        ->put('/{userId}/limits', [$anc, 'updateLimits'])->name('limits');
});
// AMIAL-MONEY-KEY-SPLIT-001: القراءة المالية لا تفتح اعتماد التسوية.
Route::prefix('settlements')->name('settlements.')->middleware('amial.idempotency')
    ->group(function () {
    Route::get('/pending', [App\Http\Controllers\Admin\AdminAgentNetworkController::class, 'pendingSettlements'])
        ->middleware('platform:platform.money.view')->name('pending');
    Route::post('/{ulid}/approve', [App\Http\Controllers\Admin\AdminAgentNetworkController::class, 'approveSettlement'])
        ->middleware('platform:platform.settlements.decide')->name('approve');
});

// ============ AMIAL-MERCHANT-RISK-001 (v2.10) ============
Route::prefix('merchants')->name('merchants.')->group(function () {
    // AMIAL-MERCHANT-VERIFY-ADMIN-001 — طابور توثيق النشاط التجاري.
    // عرض المستندات = امتثال؛ القرار = صلاحية اعتماد مستقلة.
    Route::prefix('verification')->name('verification.')->group(function () {
        Route::get('/', [MerchantVerificationAdminController::class, 'page'])
            ->middleware('platform:platform.merchants.compliance')->name('page');
        Route::get('/list.json', [MerchantVerificationAdminController::class, 'listJson'])
            ->middleware('platform:platform.merchants.compliance')->name('list');
        Route::get('/{id}/documents/{type}', [MerchantVerificationAdminController::class, 'document'])
            ->where('id', '[0-9]+')
            ->middleware('platform:platform.merchants.compliance')->name('document');
        Route::post('/{id}/approve', [MerchantVerificationAdminController::class, 'approve'])
            ->where('id', '[0-9]+')
            ->middleware('platform:platform.approvals.decide')->name('approve');
        Route::post('/{id}/reject', [MerchantVerificationAdminController::class, 'reject'])
            ->where('id', '[0-9]+')
            ->middleware('platform:platform.approvals.decide')->name('reject');
        Route::post('/{id}/resubmit', [MerchantVerificationAdminController::class, 'requestResubmission'])
            ->where('id', '[0-9]+')
            ->middleware('platform:platform.approvals.decide')->name('resubmit');
        Route::post('/{id}/identity-lookup', [MerchantVerificationAdminController::class, 'lookupIdentity'])
            ->where('id', '[0-9]+')
            ->middleware('platform:platform.merchants.compliance')->name('identity-lookup');
    });
    Route::get('/high-risk', [App\Http\Controllers\Admin\AdminMerchantRiskController::class, 'highRisk'])->name('high-risk');
    Route::get('/risk-stats', [App\Http\Controllers\Admin\AdminMerchantRiskController::class, 'riskStats'])->name('risk-stats');
    Route::get('/{userId}/risk', [App\Http\Controllers\Admin\AdminMerchantRiskController::class, 'riskDashboard'])->name('risk');
    Route::put('/{userId}/tier', [App\Http\Controllers\Admin\AdminMerchantRiskController::class, 'setTier'])->middleware('platform:platform.merchants.risk')->name('tier');
    Route::post('/{userId}/verify', [App\Http\Controllers\Admin\AdminMerchantRiskController::class, 'verify'])->middleware('platform:platform.merchants.compliance')->name('verify');
});

// ============ AMIAL-FEE-ENGINE-001 (v2.12) ============
// مركز الرسوم والأرباح — القراءة منفصلة عن الكتابة.
Route::prefix('fees')->name('fees.')->group(function () {
    // القراءة: من يحتاج الاطّلاع لا يأخذ مفتاح تغيير المال.
    Route::middleware('platform:platform.fees.view')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\FeeSchemeController::class, 'webIndex'])->name('index');
        Route::get('/profit', [App\Http\Controllers\Admin\FeeSchemeController::class, 'webProfit'])->name('profit');
        Route::get('/history/{code?}', [App\Http\Controllers\Admin\FeeSchemeController::class, 'webHistory'])->name('history');
        Route::get('/operations', [App\Http\Controllers\Admin\FeeSchemeController::class, 'webOperations'])->name('operations');
        Route::get('/policies', [App\Http\Controllers\Admin\FeeSchemeController::class, 'webPolicies'])->name('policies');
        Route::get('/drill', [App\Http\Controllers\Admin\FeeSchemeController::class, 'webDrill'])->name('drill');
    });

    Route::middleware(['platform:platform.fees.view', 'platform:platform.money.view', 'platform:platform.treasury.issue', 'throttle:6,1',
        \App\Http\Middleware\EnforceIdempotencyForProfitForms::class])->group(function () {
        Route::post('/profit/distribution', [App\Http\Controllers\Admin\FeeSchemeController::class, 'requestProfitDistribution'])->name('profit.distribution');
        Route::post('/profit/payment-record', [App\Http\Controllers\Admin\FeeSchemeController::class, 'recordProfitPayment'])->name('profit.payment-record');
    });

    // AMIAL-OWNER-CONTROL-360 · C — **مركز أرباح المنصّة**: مسارُ المال كاملًا
    // (رسومٌ → حقوق ملكية → مستحقٌّ للمالك → صرفٌ خارجيّ بإثبات) وإعدادُ
    // السياسة من اللوحة بدل مفاتيح البيئة المعطّلة افتراضًا.
    Route::prefix('profits')->name('profits.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\PlatformProfitController::class, 'index'])
            ->middleware('platform:platform.money.view')->name('index');
        Route::post('/settings', [App\Http\Controllers\Admin\PlatformProfitController::class, 'updateSettings'])
            ->middleware('platform:platform.treasury.issue')->name('settings');
        Route::post('/request', [App\Http\Controllers\Admin\PlatformProfitController::class, 'request'])
            ->middleware(['platform:platform.money.view', 'platform:platform.treasury.issue', 'throttle:6,1', \App\Http\Middleware\EnforceIdempotencyForProfitForms::class])->name('request');
        Route::post('/pay', [App\Http\Controllers\Admin\PlatformProfitController::class, 'pay'])
            ->middleware(['platform:platform.money.view', 'platform:platform.treasury.issue', 'throttle:6,1', \App\Http\Middleware\EnforceIdempotencyForProfitForms::class])->name('pay');
        Route::post('/{id}/decide', [App\Http\Controllers\Admin\PlatformProfitController::class, 'decide'])
            ->whereNumber('id')
            ->middleware(['platform:platform.money.view', 'platform:platform.treasury.issue', 'platform:platform.approvals.decide', 'throttle:6,1', \App\Http\Middleware\EnforceIdempotencyForProfitForms::class])
            ->name('decide');
    });

    Route::post('/profit/distribution/{id}/decide', [App\Http\Controllers\Admin\FeeSchemeController::class, 'decideProfitDistribution'])
        ->whereNumber('id')->middleware(['platform:platform.fees.view', 'platform:platform.money.view',
            'platform:platform.treasury.issue', 'platform:platform.approvals.decide', 'throttle:6,1',
            \App\Http\Middleware\EnforceIdempotencyForProfitForms::class])
        ->name('profit.distribution.decide');

    // الكتابة: إنشاء/محاكاة/تعطيل الرسوم فقط.
    Route::middleware('platform:platform.fees.update')->group(function () {
        Route::get('/create', [App\Http\Controllers\Admin\FeeSchemeController::class, 'webCreate'])->name('create');
        Route::post('/', [App\Http\Controllers\Admin\FeeSchemeController::class, 'webStore'])->name('store');
        Route::post('/simulate', [App\Http\Controllers\Admin\FeeSchemeController::class, 'simulate'])->name('simulate');
        Route::post('/{id}/deactivate', [App\Http\Controllers\Admin\FeeSchemeController::class, 'webDeactivate'])->name('deactivate');
    });
});


// ============ AMIAL-OBSERVABILITY-001 — صحّة النظام ومركز الأخطاء ============
Route::get('/system/health', [\App\Http\Controllers\Admin\SystemHealthController::class, 'index'])
    ->middleware('platform:platform.audit.view')->name('system.health');

Route::post('/system/errors/{id}/retry-backup', [\App\Http\Controllers\Admin\SystemHealthController::class, 'retryBackup'])
    ->whereNumber('id')->middleware(['platform:platform.ops.retry', 'throttle:3,10'])->name('system.errors.retry-backup');

Route::post('/system/errors/{id}', [\App\Http\Controllers\Admin\SystemHealthController::class, 'updateError'])
    ->where('id', '[0-9]+')
    ->middleware('platform:platform.ops.retry')->name('system.errors.update');

Route::post('/system/health/run-check', [\App\Http\Controllers\Admin\SystemHealthController::class, 'runCheck'])
    ->middleware(['platform:platform.ops.retry', 'throttle:10,1'])->name('system.health.run-check');

Route::post('/system/muwathaq/dispatch-pending', [\App\Http\Controllers\Admin\SystemHealthController::class, 'dispatchMuwathaq'])
    ->middleware(['platform:platform.ops.retry', 'throttle:6,1'])->name('system.muwathaq.dispatch');

// ============ AMIAL-SENTINEL-001 — Security Sentinel Dashboard ============
Route::prefix('sentinel')->name('sentinel.')->group(function () {
    Route::get('/', [App\Http\Controllers\Admin\SentinelDashboardController::class, 'index'])
        ->middleware('platform:platform.security.act')->name('index');
    Route::post('/policy', [App\Http\Controllers\Admin\SentinelDashboardController::class, 'updatePolicy'])
        ->middleware('platform:platform.security.act')->name('policy.update');
    Route::post('/whitelist', [App\Http\Controllers\Admin\SentinelDashboardController::class, 'whitelistIp'])
        ->middleware('platform:platform.security.act')->name('whitelist');
    Route::post('/block', [App\Http\Controllers\Admin\SentinelDashboardController::class, 'block'])
        ->middleware('platform:platform.security.act')->name('block');
    Route::post('/unblock', [App\Http\Controllers\Admin\SentinelDashboardController::class, 'unblock'])
        ->middleware('platform:platform.security.act')->name('unblock');

    // AMIAL-OWNER-CONTROL-360 · J — دورةُ الحادث الأمنيّ: تُفتح وتُغلق بأثر.
    Route::get('/alerts', [App\Http\Controllers\Admin\SecurityAlertsController::class, 'index'])
        ->middleware('platform:platform.security.act')->name('alerts.index');
    Route::post('/alerts/{id}/acknowledge', [App\Http\Controllers\Admin\SecurityAlertsController::class, 'acknowledge'])
        ->whereNumber('id')->middleware(['platform:platform.security.act', 'throttle:30,1'])->name('security-alerts.acknowledge');
    Route::post('/alerts/{id}/resolve', [App\Http\Controllers\Admin\SecurityAlertsController::class, 'resolve'])
        ->whereNumber('id')->middleware(['platform:platform.security.act', 'throttle:30,1'])->name('security-alerts.resolve');
    Route::post('/alerts/{id}/reopen', [App\Http\Controllers\Admin\SecurityAlertsController::class, 'reopen'])
        ->whereNumber('id')->middleware(['platform:platform.security.act', 'throttle:30,1'])->name('security-alerts.reopen');
});

// ============ AMIAL-EXEC-DASHBOARD-001 — Executive Dashboard ============
Route::prefix('executive')->name('executive.')->middleware('platform:platform.analytics.view')->group(function () {
    Route::get('/', [App\Http\Controllers\Admin\ExecutiveDashboardController::class, 'index'])->name('index');
    Route::get('/summary', [App\Http\Controllers\Admin\ExecutiveDashboardController::class, 'summary'])->name('summary');
});

// ============ AMIAL-ADMIN-HUB-001 — اللوحات المركزية الأربع ============
Route::prefix('operations/{area}')->name('operations.')->group(function () {
    $desk = \App\Http\Controllers\Admin\OperationsDeskController::class;
    // The middleware resolves the area to its existing read and execution
    // permissions before validation, throttling/idempotency, or side effects.
    // The controller retains its checks as defence in depth.
    Route::get('/', [$desk, 'index'])->middleware('platform:operations-area-read')->name('index');
    Route::post('/policy', [$desk, 'policy'])->middleware(['platform:operations-area-write','throttle:20,1','amial.idempotency'])->name('policy');
    Route::post('/records/{id}', [$desk, 'note'])->whereNumber('id')->middleware(['platform:operations-area-write','throttle:30,1'])->name('note');
    Route::get('/handover/{id}', [$desk, 'handover'])->whereNumber('id')->middleware('platform:operations-area-write')->name('handover');
    Route::get('/evidence/{event}', [$desk, 'evidence'])->whereNumber('event')->middleware('platform:operations-area-write')->name('evidence');
});

Route::prefix('settlements/handovers')->name('cash-handovers.')->group(function () {
    $controller = \App\Http\Controllers\Admin\AdminAgentNetworkController::class;
    Route::get('pending', [$controller, 'pendingHandovers'])
        ->middleware('platform:platform.money.view')->name('pending');
    Route::post('{ulid}/confirm', [$controller, 'confirmHandover'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware(['platform:platform.settlements.decide', 'amial.idempotency'])->name('confirm');
    Route::post('{ulid}/dispute', [$controller, 'disputeHandover'])
        ->where('ulid', '[A-Z0-9]{26}')->middleware(['platform:platform.settlements.decide', 'amial.idempotency'])->name('dispute');
});

Route::prefix('hub')->name('hub.')->middleware('amial.idempotency')->group(function () {
    $hc = App\Http\Controllers\Admin\AdminHubController::class;

    // الصفحات
    // مرآة الحسابات الجديدة داخل أميال باي: قراءة فقط. قرار الحساب لا يمر
    // من لوحة الإدارة بل من موثّق عبر القناة الموقّعة.
    Route::get('/muwathaq-openings', [App\Http\Controllers\Admin\MuwathaqOpeningApprovalController::class, 'index'])->middleware('platform:platform.customers.view')->name('muwathaq-openings.index');
    // سجلّ كلّ حسابات موثّق بكلّ أنواعها وحالاتها (قراءة فقط؛ الوثائق تُفتح في موثّق لا هنا).
    // AMIAL-SEC-IDENTITY-PRIVATE-001 — صورُ الهويّة القديمة: للموظّف المصرَّح وحدَه.
    Route::get('/legacy-identity/{file}', \App\Http\Controllers\Admin\LegacyIdentityImageController::class)->middleware('platform:platform.customers.view')->where('file', '[A-Za-z0-9._-]+')->name('legacy-identity');
    Route::get('/muwathaq-accounts', [App\Http\Controllers\Admin\MuwathaqOpeningApprovalController::class, 'registry'])->middleware('platform:platform.customers.view')->name('muwathaq-accounts.index');
    Route::get('/muwathaq-accounts.json', [App\Http\Controllers\Admin\MuwathaqOpeningApprovalController::class, 'registryList'])->middleware('platform:platform.customers.view')->name('muwathaq-accounts.list');
    Route::get('/muwathaq-openings.json', [App\Http\Controllers\Admin\MuwathaqOpeningApprovalController::class, 'list'])->middleware('platform:platform.customers.view')->name('muwathaq-openings.list');
    Route::get('/customers', [$hc, 'customers'])->middleware('platform:platform.customers.view')->name('customers');
    Route::get('/agents', [$hc, 'agents'])->middleware('platform:platform.customers.view')->name('agents');
    Route::get('/merchants', [$hc, 'merchants'])->middleware('platform:platform.customers.view')->name('merchants');
    // AMIAL-OPERATOR-RBAC-003: الصفحة لا الفعلَ وحده — صفحةٌ تعرض أرصدة
    // المنصّة وحركتها تُسرّب ما لا يجوز، وإن كان زرُّها محروساً.
    Route::get('/finance', [$hc, 'finance'])
        ->middleware('platform:platform.money.view')->name('finance');

    // JSON قوائم
    // AMIAL-OWNER-CONTROL-360 · DATA-DOORS — **البياناتُ خلفَ الصلاحية نفسها.**
    // كانت هذه النقاط تُرجع قوائمَ العملاء وحركاتهم وحالة KYC لأيّ مشرفٍ
    // نشطٍ بلا `platform.customers.view`، بينما شاشاتُها محميّةٌ بها.
    Route::get('/{slug}/users.json', [$hc, 'usersJson'])
        ->where('slug', 'customers|agents')
        ->middleware('platform:platform.customers.view')->name('users.json');
    Route::get('/{slug}/kyc.json', [$hc, 'kycJson'])
        ->where('slug', 'customers|agents')
        ->middleware('platform:platform.customers.view')->name('kyc.json');
    Route::get('/users/{id}/transactions.json', [$hc, 'userTransactionsJson'])
        ->where('id', '[0-9]+')
        ->middleware('platform:platform.customers.view')->name('users.transactions');

    // صفحة تفاصيل الحساب الكاملة (بيانات + وثائق + مخاطر AML + سجل + إضافات الدور)
    Route::get('/account/{id}', [$hc, 'account'])->where('id', '[0-9]+')
        ->middleware('platform:platform.customers.view')->name('account');
    Route::get('/users/{id}/detail.json', [$hc, 'accountDetailJson'])
        ->where('id', '[0-9]+')
        ->middleware('platform:platform.customers.view')->name('users.detail');

    // ورقة الحساب تحمل صور الوثائق المفكوكة، لذلك لا تكفي صلاحية رؤية
    // الحساب العامة: يلزم الباب نفسه الذي يجيز مراجعة مستندات KYC.
    Route::get('/account/{user}/print', [AccountDossierPrintController::class, 'show'])
        ->where('user', '[0-9]+')
        ->middleware(['platform:platform.customers.kyc.view', 'platform:platform.customers.freeze'])
        ->name('account.print');

    // AMIAL-ADMIN-EDIT-001 — حالة الحساب + رفع الوثائق + تعديل بياناته.
    // هذه الثلاثة هي مصدر نافذة «تعديل». حذفها يترك الواجهة موجودة لكن
    // loadEditInner يتوقف عند readiness.json بـ404 فتختفي كل الأقسام.
    Route::get('/users/{id}/readiness.json', [$hc, 'accountReadinessJson'])
        ->where('id', '[0-9]+')
        ->middleware('platform:platform.customers.view')->name('users.readiness');

    Route::post('/users/{id}/documents', [$hc, 'uploadDocument'])
        ->where('id', '[0-9]+')
        ->middleware('platform:platform.customers.kyc.request')->name('users.documents.upload');

    Route::post('/users/{id}/profile', [$hc, 'updateProfile'])
        ->where('id', '[0-9]+')
        ->middleware('platform:platform.customers.lifecycle.manage')->name('users.profile.update');

    // إجراءات
    Route::post('/{slug}/users', [AccountOpeningBoundaryController::class, 'operator'])
        ->where('slug', 'customers|agents')->middleware('platform:platform.customers.lifecycle.manage')->name('users.store');
    Route::post('/users/{id}/toggle-active', [$hc, 'toggleActive'])
        ->where('id', '[0-9]+')->middleware('platform:platform.customers.freeze')->name('users.toggle-active');
    Route::post('/users/{id}/kyc', [$hc, 'kycStatus'])
        ->where('id', '[0-9]+')
        ->middleware('platform:platform.approvals.decide')
        ->name('users.kyc');
    Route::post('/transfer', [$hc, 'transfer'])
        ->middleware('platform:platform.treasury.issue')->name('transfer');
    Route::post('/agents/{id}/credit', [$hc, 'agentCredit'])
        ->where('id', '[0-9]+')
        ->middleware('platform:platform.treasury.issue')->name('agents.credit');

    // AMIAL-AGENT-SUPERVISION-001 — إشراف الإدارة على شبكة شركات الصرافة
    $asc = App\Http\Controllers\Admin\AgentSupervisionController::class;
    Route::middleware('platform:platform.customers.view')->group(function () use ($asc) {
        Route::get('/agents/network.json', [$asc, 'network'])->name('agents.network');
        Route::get('/agents/branches.json', [$asc, 'branches'])->name('agents.branches');
        Route::get('/agents/movements.json', [$asc, 'movements'])->name('agents.movements');
    });

    // AMIAL-SETTLEMENT-ENGINE-001 — التوازن بين الرصيد والنقد
    Route::get('/agents/settlement.json', [$asc, 'settlementScan'])
        ->middleware('platform:platform.money.view')->name('agents.settlement');
    Route::get('/agents/{id}/settlement.json', [$asc, 'agentSettlement'])
        ->where('id', '[0-9]+')
        ->middleware('platform:platform.money.view')->name('agents.settlement.one');

    // AMIAL-DAILY-SETTLEMENT-001 — إقفال يوم الشبكة والتحوّل ورقاً/رصيداً
    Route::get('/agents/daily.json', [$asc, 'dailyBoard'])
        ->middleware('platform:platform.money.view')->name('agents.daily');
    Route::get('/agents/daily/{ulid}.json', [$asc, 'dailyOne'])
        ->middleware('platform:platform.money.view')->name('agents.daily.one');
    Route::post('/agents/daily/{ulid}/accept', [$asc, 'dailyAccept'])
        ->middleware('platform:platform.settlements.decide')->name('agents.daily.accept');
    Route::post('/agents/daily/{ulid}/reject', [$asc, 'dailyReject'])
        ->middleware('platform:platform.settlements.decide')->name('agents.daily.reject');
    Route::post('/agents/daily/unlock', [$asc, 'dailyUnlock'])
        ->middleware('platform:platform.settlements.decide')->name('agents.daily.unlock');

    // المالية
    // AMIAL-OPERATOR-RBAC-003: شحنُ محفظة وكيلٍ من المنصّة.
    Route::post('/finance/topup', [$hc, 'adminTopup'])
        ->middleware('platform:platform.treasury.issue')->name('finance.topup');
    Route::get('/finance/stats.json', [$hc, 'financeStats'])
        ->middleware('platform:platform.money.view')->name('finance.stats');
    Route::get('/finance/feed.json', [$hc, 'financeFeed'])
        ->middleware('platform:platform.money.view')->name('finance.feed');

    // لوحة الاشتراكات (الباقات) — حقيقية عبر SubscriptionService
    Route::get('/subscriptions', [$hc, 'subscriptions'])->middleware('platform:platform.settings.manage')->name('subscriptions');
    Route::get('/subscriptions/list.json', [$hc, 'subsList'])->middleware('platform:platform.settings.manage')->name('subscriptions.list');
    Route::post('/subscriptions/{merchantId}/plan', [$hc, 'subsChangePlan'])
        ->where('merchantId', '[0-9]+')->middleware('platform:platform.settings.manage')->name('subscriptions.plan');
    Route::post('/subscriptions/{merchantId}/extend', [$hc, 'subsExtend'])
        ->where('merchantId', '[0-9]+')->middleware('platform:platform.settings.manage')->name('subscriptions.extend');

    // AMIAL-PLAN-CATALOG-001 — كتالوج الباقات: اسم · سعر · ميزات · حدود · مدد بخصم.
    $pc = App\Http\Controllers\Admin\PlanCatalogController::class;
    Route::get('/plans', [$pc, 'page'])->middleware('platform:platform.settings.manage')->name('plans');
    Route::get('/plans/list.json', [$pc, 'list'])->middleware('platform:platform.settings.manage')->name('plans.list');
    Route::post('/plans', [$pc, 'store'])->middleware('platform:platform.settings.manage')->name('plans.store');
    Route::post('/plans/{plan}', [$pc, 'update'])->where('plan', '[0-9]+')->middleware('platform:platform.settings.manage')->name('plans.update');
    Route::post('/plans/{plan}/toggle', [$pc, 'toggle'])->where('plan', '[0-9]+')->middleware('platform:platform.settings.manage')->name('plans.toggle');

    // لوحة النزاعات — واجهة فوق مسارات safe-payments الموجودة (JSON)
    Route::get('/disputes', [$hc, 'disputes'])->middleware('platform:platform.transactions.view')->name('disputes');

    // لوحة التحقق — اعتماد/رفض/حظر الحسابات المسجَّلة ذاتياً (كل الأدوار)
    // AMIAL-ZONE-PANEL-001 — لوحة المناطق (نطاق التشغيل، العالقون، المخالفات)
    Route::prefix('zones')->name('zones.')->group(function () {
        $zc = App\Http\Controllers\Admin\ZoneControlController::class;
        Route::get('/', [$zc, 'index'])
            ->middleware('platform:platform.zones.view')->name('index');
        Route::get('/summary.json', [$zc, 'summary'])
            ->middleware('platform:platform.zones.view')->name('summary');
        Route::get('/events.json', [$zc, 'events'])
            ->middleware('platform:platform.zones.view')->name('events');
        Route::post('/operational-policy', [$zc, 'updateOperationalPolicy'])
            ->middleware(['platform:platform.zones.policy.update', 'amial.idempotency'])
            ->name('operational-policy.update');
        Route::get('/users/{id}/geo-check.json', [$zc, 'geoCheck'])
            ->middleware('platform:platform.zones.audit.view')
            ->where('id', '[0-9]+')->name('geo-check');
        Route::post('/users/{id}/reassign', [$zc, 'reassign'])
            ->middleware('platform:platform.zones.override')
            ->where('id', '[0-9]+')->name('reassign');
    });

    Route::get('/verification', [$hc, 'verification'])->middleware('platform:platform.customers.kyc.view')->name('verification');
    Route::get('/verification/list.json', [$hc, 'verificationJson'])->middleware('platform:platform.customers.kyc.view')->name('verification.list');

    // لوحة التسويات — تسويات الوكلاء (اعتماد/رفض مع دفتر القيود)
    Route::get('/settlements', [$hc, 'settlements'])
        ->middleware('platform:platform.money.view')->name('settlements');
    // والـJSON كذلك: حراسةُ الصفحة وحدها تترك البيانات مفتوحةً لمن يعرف
    // عنوانها — وهو أوّل ما يُجرَّب.
    Route::get('/settlements/list.json', [$hc, 'settlementsJson'])
        ->middleware('platform:platform.money.view')->name('settlements.list');
    Route::post('/settlements/{ulid}/approve', [$hc, 'settlementApprove'])
        ->where('ulid', '[A-Z0-9]{26}')
        ->middleware('platform:platform.settlements.decide')->name('settlements.approve');
    Route::post('/settlements/{ulid}/reject', [$hc, 'settlementReject'])
        ->where('ulid', '[A-Z0-9]{26}')
        ->middleware('platform:platform.settlements.decide')->name('settlements.reject');

    // لوحة الموظفين — طاقم نقاط بيع التجّار (تفعيل/تعطيل)
    Route::get('/staff', [$hc, 'staff'])->middleware('platform:platform.staff.view')->name('staff');
    Route::get('/staff/list.json', [$hc, 'staffJson'])->middleware('platform:platform.staff.view')->name('staff.list');
    Route::post('/staff/{id}/toggle-active', [$hc, 'staffToggle'])
        ->where('id', '[0-9]+')->middleware('platform:platform.staff.manage')->name('staff.toggle');

    // لوحة الإعدادات — تحكّم بضغطة زر (بلا كود)
    Route::get('/settings', [$hc, 'settings'])->middleware('platform:platform.settings.manage')->name('settings');
    Route::post('/settings/flag', [$hc, 'settingsToggle'])->middleware('platform:platform.settings.update')->name('settings.flag');
});

// ============ AMIAL-OPS-CONSOLE-001 — حالة التشغيل (فريق الصيانة) ============
//
// العرض يحتاج ops.view، وإعادة التشغيل تحتاج ops.retry — فمن يراقب ليس
// بالضرورة من يتدخّل، وفصلُهما يسمح بمنح المراقبة لمن لا يُؤذن له بالتغيير.
Route::prefix('ops')->name('ops.')->group(function () {
    Route::get('/', [OpsConsoleController::class, 'index'])
        ->middleware('platform:platform.ops.view')->name('index');

    Route::post('/retry', [OpsConsoleController::class, 'retry'])
        ->middleware('platform:platform.ops.retry')->name('retry');

    Route::post('/pdf-doctor', [OpsConsoleController::class, 'pdfDoctor'])
        ->middleware('platform:platform.ops.retry')->name('pdf-doctor');

    // إدارة موظفي المنصّة لها صلاحياتها المستقلة عن إعدادات النظام:
    // القراءة لا تمنح حق إنشاء/تعديل الموظفين، والكتابة لا تُستعار من settings.
    Route::get('/roles', [OperatorRolesController::class, 'index'])
        ->middleware('platform:platform.staff.view')->name('roles.index');

    Route::post('/roles/{userId}', [OperatorRolesController::class, 'update'])
        ->where('userId', '[0-9]+')
        ->middleware('platform:platform.staff.manage')->name('roles.update');

    Route::post('/operators', [OperatorRolesController::class, 'store'])
        ->middleware('platform:platform.staff.manage')->name('operators.store');
});

// ============ SAHER-FOUNDATION-008 — رادار الجودة والأمان ============
// القراءة، الدليل، التشغيل والحكم أربع صلاحيات مستقلة.
Route::prefix('saher')->name('saher.')->group(function () {
    Route::get('/', [SaherController::class, 'index'])
        ->middleware('platform:saher.view')->name('index');
    Route::get('/findings/{id}', [SaherController::class, 'show'])
        ->where('id', '[0-9]+')
        ->middleware('platform:saher.findings.view')->name('show');
    Route::post('/scan', [SaherController::class, 'scan'])
        ->middleware('platform:saher.scan.run')->name('scan');
    Route::post('/findings/{id}/rule', [SaherController::class, 'rule'])
        ->where('id', '[0-9]+')
        ->middleware('platform:saher.findings.suppress')->name('rule');
    // Emergency containment is separate from source-code remediation.
    Route::post('/findings/{id}/quarantine', [SaherAutoFixController::class, 'quarantine'])
        ->where('id', '[0-9]+')
        ->middleware(['platform:saher.findings.view', 'platform:saher.autofix.quarantine'])
        ->name('quarantine');
    Route::post('/findings/{id}/quarantine/unblock', [SaherAutoFixController::class, 'release'])
        ->where('id', '[0-9]+')
        ->middleware(['platform:saher.findings.view', 'platform:saher.autofix.quarantine'])
        ->name('quarantine.unblock');
    Route::post('/findings/{id}/remediation', [SaherRemediationController::class, 'open'])
        ->where('id', '[0-9]+')
        ->middleware(['platform:saher.findings.view', 'platform:saher.autofix.plan', 'throttle:5,1'])
        ->name('remediation.open');
});

// ============ AMIAL-SUPERVISION-001 — لوحة الإشراف ============
//
// قراءةٌ محضة: الإشراف رقابةٌ على التنفيذ لا تنفيذ، فلا فعل هنا يُغيّر شيئاً.
Route::get('/supervision', [SupervisionController::class, 'index'])
    ->middleware('platform:platform.audit.view')->name('supervision.index');

// ============ AMIAL-VAULT-ADMIN-001 — مركز الأرشيف المصرفي والخزنة الرقمية ============
//
// فصلٌ صارم بين القراءة والكتابة حفاظاً على ثابت المدقّق (ReadOnlyAuditorTest):
// - صلاحيتا القراءة والتنزيل على مسارَي GET فقط.
// - التجميد القانوني والتصدير وفحص السلامة لكلٍّ منها صلاحية كتابة مستقلة على POST فقط.
Route::prefix('vault')->name('vault.')->group(function () {
    $vc = \App\Http\Controllers\Admin\AdminVaultController::class;

    Route::get('/', [$vc, 'index'])
        ->middleware('platform:platform.vault.view')->name('index');

    Route::get('/documents/{ulid}/download', [$vc, 'downloadDocument'])
        ->where('ulid', '[A-Z0-9]{26}')
        ->middleware('platform:platform.vault.documents.download')
        ->name('documents.download');

    Route::post('/legal-holds', [$vc, 'requestLegalHold'])
        ->middleware(['platform:platform.vault.legal_hold.request', 'amial.idempotency'])
        ->name('legal-holds.store');

    Route::post('/legal-holds/{id}/release', [$vc, 'requestReleaseLegalHold'])
        ->where('id', '[0-9]+')
        ->middleware(['platform:platform.vault.legal_hold.request', 'amial.idempotency'])
        ->name('legal-holds.release');

    Route::post('/exports', [$vc, 'requestExport'])
        ->middleware(['platform:platform.vault.export.request', 'amial.idempotency'])
        ->name('exports.store');

    Route::post('/integrity-run', [$vc, 'runIntegrity'])
        ->middleware(['platform:platform.vault.integrity.run', 'amial.idempotency'])
        ->name('integrity.run');
});

Route::prefix('review-queue/{area}')->name('review.')->group(function () {
    Route::get('/', [ReviewQueueController::class, 'index'])
        ->middleware('platform:'.PlatformPermissionMiddleware::REVIEW_READ)
        ->name('index');
    Route::post('/', [ReviewQueueController::class, 'save'])
        ->middleware(['platform:'.PlatformPermissionMiddleware::REVIEW_WRITE, 'throttle:20,1'])
        ->name('save');
    Route::post('/{id}/decision', [ReviewQueueController::class, 'decide'])
        ->whereNumber('id')
        ->middleware([
            'platform:'.PlatformPermissionMiddleware::REVIEW_READ,
            'platform:platform.approvals.decide',
            'throttle:12,1',
        ])->name('decide');
});
