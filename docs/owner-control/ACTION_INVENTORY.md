# جرد إجراءات المنصّة — مولَّد من الكود

**المصدر:** `route:list` على رأس الفرع + مسح أجساد الدوال في `app/`.
**إجمالي المسارات المغيّرة للحالة:** 725.

## حسب المجال

| المجال | الكل | مباشر | عبر خدمة | غير موصول | مجمّد |
|---|---|---|---|---|---|
| api | 358 | 1 | 3 | 354 | 0 |
| admin | 256 | 4 | 12 | 240 | 0 |
| merchant(FROZEN) | 55 | 0 | 0 | 0 | 55 |
| agent | 37 | 0 | 1 | 36 | 0 |
| public | 19 | 0 | 0 | 19 | 0 |

## مسارات الإدارة غير الموصولة بسجلّ الحوكمة

هذه إجراءاتٌ موجودةٌ وتعمل، لكنها لا تمرّ بـ`OwnerDirectiveService` ولا تُصنَّف في
`OwnerActionPolicy` — فالمالك لا يملك عليها إثباتًا مرتبطًا بالطلب، والمراجعة لا تعرف
أنها حوكمة. العدد:
**240** من 256.

| method | uri | controller | الصلاحيات |
|---|---|---|---|
| POST | `admin/amial/2fa/confirm` | `App\Http\Controllers\Admin\Admin2FAController@confirm` | — |
| POST | `admin/amial/2fa/disable` | `App\Http\Controllers\Admin\Admin2FAController@disable` | — |
| POST | `admin/amial/2fa/regenerate-recovery-codes` | `App\Http\Controllers\Admin\Admin2FAController@regenerateRecoveryCodes` | — |
| POST | `admin/amial/2fa/setup` | `App\Http\Controllers\Admin\Admin2FAController@setup` | — |
| POST | `admin/amial/agents/{userId}/approve` | `App\Http\Controllers\Admin\AdminAgentNetworkController@approve` | platform.customers.freeze |
| PUT | `admin/amial/agents/{userId}/limits` | `App\Http\Controllers\Admin\AdminAgentNetworkController@updateLimits` | platform.money.move |
| POST | `admin/amial/agents/{userId}/suspend` | `App\Http\Controllers\Admin\AdminAgentNetworkController@suspend` | platform.customers.freeze |
| POST | `admin/amial/aml/alerts/{ulid}/resolve` | `App\Http\Controllers\Admin\AdminAmlController@resolveAlert` | platform.aml.investigate |
| POST | `admin/amial/aml/flagged/{ulid}/approve` | `App\Http\Controllers\Admin\AdminAmlController@approveFlagged` | platform.aml.decide |
| POST | `admin/amial/aml/flagged/{ulid}/reject` | `App\Http\Controllers\Admin\AdminAmlController@rejectFlagged` | platform.aml.decide |
| POST | `admin/amial/aml/investigations` | `App\Http\Controllers\Admin\AdminAmlController@openInvestigation` | platform.aml.investigate |
| POST | `admin/amial/aml/investigations/{id}/action` | `App\Http\Controllers\Admin\AdminAmlController@investigationAction` | platform.aml.decide |
| POST | `admin/amial/aml/investigations/{id}/close` | `App\Http\Controllers\Admin\AdminAmlController@closeInvestigation` | platform.aml.decide |
| POST | `admin/amial/aml/investigations/{id}/evidence` | `App\Http\Controllers\Admin\AdminAmlController@investigationEvidence` | platform.aml.investigate |
| POST | `admin/amial/aml/investigations/{id}/reopen` | `App\Http\Controllers\Admin\AdminAmlController@reopenInvestigation` | platform.aml.decide |
| POST | `admin/amial/aml/investigations/{id}/str` | `App\Http\Controllers\Admin\AdminAmlController@generateStr` | platform.aml.investigate |
| POST | `admin/amial/aml/reports/ctr` | `App\Http\Controllers\Admin\AdminAmlController@generateCtr` | platform.aml.investigate |
| POST | `admin/amial/aml/reports/{id}/submit` | `App\Http\Controllers\Admin\AdminAmlController@submitReport` | platform.aml.decide |
| PATCH | `admin/amial/aml/rules/{id}` | `App\Http\Controllers\Admin\AdminAmlController@updateRule` | platform.aml.decide |
| POST | `admin/amial/aml/rules/{id}/toggle` | `App\Http\Controllers\Admin\AdminAmlController@toggleRule` | platform.aml.decide |
| POST | `admin/amial/aml/sanctions/{id}/review` | `App\Http\Controllers\Admin\AdminAmlController@reviewSanction` | platform.aml.decide |
| POST | `admin/amial/aml/users/{userId}/override` | `App\Http\Controllers\Admin\AdminAmlController@setUserOverride` | platform.aml.decide |
| POST | `admin/amial/catalog` | `App\Http\Controllers\Admin\ProductCatalogCenterController@store` | platform.settings.update |
| POST | `admin/amial/catalog/images` | `App\Http\Controllers\Admin\ProductCatalogCenterController@uploadImage` | platform.settings.update |
| POST | `admin/amial/catalog/import` | `App\Http\Controllers\Admin\ProductCatalogCenterController@import` | platform.settings.update |
| POST | `admin/amial/catalog/{id}/review` | `App\Http\Controllers\Admin\ProductCatalogCenterController@review` | platform.settings.update |
| POST | `admin/amial/charity/campaigns/{ulid}/approve` | `App\Http\Controllers\Admin\AdminCharityController@approveCampaign` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/campaigns/{ulid}/archive` | `App\Http\Controllers\Admin\AdminCharityController@archiveCampaign` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/campaigns/{ulid}/cancel` | `App\Http\Controllers\Admin\AdminCharityController@cancelCampaign` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/campaigns/{ulid}/close` | `App\Http\Controllers\Admin\AdminCharityController@closeCampaign` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/campaigns/{ulid}/delete` | `App\Http\Controllers\Admin\AdminCharityController@deleteCampaign` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/campaigns/{ulid}/pause` | `App\Http\Controllers\Admin\AdminCharityController@pauseCampaign` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/campaigns/{ulid}/reject` | `App\Http\Controllers\Admin\AdminCharityController@rejectCampaign` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/campaigns/{ulid}/submit` | `App\Http\Controllers\Admin\AdminCharityController@submitCampaignDraft` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/donations/{ulid}/refund` | `App\Http\Controllers\Admin\AdminCharityController@refundDonation` | platform.money.move platform.transactions.view |
| POST | `admin/amial/charity/organizations` | `App\Http\Controllers\Admin\AdminCharityController@createOrg` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/organizations/{orgUlid}/campaigns` | `App\Http\Controllers\Admin\AdminCharityController@createCampaign` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/organizations/{ulid}/reject` | `App\Http\Controllers\Admin\AdminCharityController@rejectOrg` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/organizations/{ulid}/suspend` | `App\Http\Controllers\Admin\AdminCharityController@suspendOrg` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/organizations/{ulid}/verify` | `App\Http\Controllers\Admin\AdminCharityController@verifyOrg` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/charity/settlements/generate` | `App\Http\Controllers\Admin\AdminCharityController@generateSettlement` | platform.money.move platform.transactions.view |
| POST | `admin/amial/charity/settlements/{ulid}/payout` | `App\Http\Controllers\Admin\AdminCharityController@payoutSettlement` | platform.money.move platform.transactions.view |
| POST | `admin/amial/charity/settlements/{ulid}/transferred` | `App\Http\Controllers\Admin\AdminCharityController@markTransferred` | platform.money.move platform.transactions.view |
| POST | `admin/amial/charity/uploads` | `App\Http\Controllers\Admin\AdminCharityController@uploadImage` | platform.approvals.decide platform.transactions.view |
| POST | `admin/amial/control-center/approvals/{id}` | `App\Http\Controllers\Admin\ControlCenterController@decide` | platform.control.approve |
| POST | `admin/amial/control-center/approvals/{id}/cancel` | `App\Http\Controllers\Admin\ControlCenterController@cancel` | platform.settings.update |
| POST | `admin/amial/control-center/features/{key}` | `App\Http\Controllers\Admin\ControlCenterController@change` | platform.settings.update |
| POST | `admin/amial/customer/{id}/action` | `App\Http\Controllers\Admin\CustomerCenterController@act` | platform.customers.view |
| POST | `admin/amial/email-center/challenges/{challengeId}/revoke` | `App\Http\Controllers\Admin\EmailVerificationCenterController@revoke` | platform.email.manage |
| POST | `admin/amial/entitlements/matrix` | `App\Http\Controllers\Admin\EntitlementCenterController@setCell` | platform.settings.manage |
| DELETE | `admin/amial/entitlements/matrix` | `App\Http\Controllers\Admin\EntitlementCenterController@resetCell` | platform.settings.manage |
| POST | `admin/amial/entitlements/merchants/{id}/override` | `App\Http\Controllers\Admin\EntitlementCenterController@setOverride` | platform.settings.manage |
| DELETE | `admin/amial/entitlements/merchants/{id}/override/{overrideId}` | `App\Http\Controllers\Admin\EntitlementCenterController@removeOverride` | platform.settings.manage |
| POST | `admin/amial/evidence-requests/{kind}/{reference}` | `App\Http\Controllers\Admin\EvidenceRequestController@store` | platform.money.move |
| POST | `admin/amial/fees` | `App\Http\Controllers\Admin\FeeSchemeController@webStore` | platform.fees.update |
| POST | `admin/amial/fees/profit/distribution` | `App\Http\Controllers\Admin\FeeSchemeController@requestProfitDistribution` | platform.fees.view platform.money.view platform.treasury.issue |
| POST | `admin/amial/fees/profit/payment-record` | `App\Http\Controllers\Admin\FeeSchemeController@recordProfitPayment` | platform.fees.view platform.money.view platform.treasury.issue |
| POST | `admin/amial/fees/simulate` | `App\Http\Controllers\Admin\FeeSchemeController@simulate` | platform.fees.update |
| POST | `admin/amial/fees/{id}/deactivate` | `App\Http\Controllers\Admin\FeeSchemeController@webDeactivate` | platform.fees.update |
| POST | `admin/amial/fx/rates` | `App\Http\Controllers\Admin\FxRateController@save` | platform.money.move |
| POST | `admin/amial/hub/agents/{id}/credit` | `App\Http\Controllers\Admin\AdminHubController@agentCredit` | platform.treasury.issue |
| POST | `admin/amial/hub/limits/tiers/{tier}` | `App\Http\Controllers\Admin\UserLimitCenterController@updateTierPolicy` | platform.settings.update |
| POST | `admin/amial/hub/limits/users/{userId}` | `App\Http\Controllers\Admin\UserLimitCenterController@update` | platform.customers.limits.update |
| POST | `admin/amial/hub/plans` | `App\Http\Controllers\Admin\PlanCatalogController@store` | platform.settings.manage |
| POST | `admin/amial/hub/plans/{plan}` | `App\Http\Controllers\Admin\PlanCatalogController@update` | platform.settings.manage |
| POST | `admin/amial/hub/plans/{plan}/toggle` | `App\Http\Controllers\Admin\PlanCatalogController@toggle` | platform.settings.manage |
| POST | `admin/amial/hub/settings/flag` | `App\Http\Controllers\Admin\AdminHubController@settingsToggle` | platform.settings.update |
| POST | `admin/amial/hub/settlements/{ulid}/approve` | `App\Http\Controllers\Admin\AdminHubController@settlementApprove` | platform.settlements.decide |
| POST | `admin/amial/hub/settlements/{ulid}/reject` | `App\Http\Controllers\Admin\AdminHubController@settlementReject` | platform.settlements.decide |
| POST | `admin/amial/hub/staff/{id}/toggle-active` | `App\Http\Controllers\Admin\AdminHubController@staffToggle` | platform.staff.manage |
| POST | `admin/amial/hub/subscriptions/{merchantId}/extend` | `App\Http\Controllers\Admin\AdminHubController@subsExtend` | platform.settings.manage |
| POST | `admin/amial/hub/subscriptions/{merchantId}/plan` | `App\Http\Controllers\Admin\AdminHubController@subsChangePlan` | platform.settings.manage |
| POST | `admin/amial/hub/transfer` | `App\Http\Controllers\Admin\AdminHubController@transfer` | platform.treasury.issue |
| POST | `admin/amial/hub/users/{id}/documents` | `App\Http\Controllers\Admin\AdminHubController@uploadDocument` | platform.customers.kyc.request |
| POST | `admin/amial/hub/users/{id}/kyc` | `App\Http\Controllers\Admin\AdminHubController@kycStatus` | platform.approvals.decide |
| POST | `admin/amial/hub/users/{id}/profile` | `App\Http\Controllers\Admin\AdminHubController@updateProfile` | platform.customers.lifecycle.manage |
| POST | `admin/amial/hub/users/{id}/toggle-active` | `App\Http\Controllers\Admin\AdminHubController@toggleActive` | platform.customers.freeze |
| POST | `admin/amial/hub/zones/operational-policy` | `App\Http\Controllers\Admin\ZoneControlController@updateOperationalPolicy` | platform.zones.policy.update |
| POST | `admin/amial/hub/zones/users/{id}/reassign` | `App\Http\Controllers\Admin\ZoneControlController@reassign` | platform.zones.override |
| POST | `admin/amial/hub/{slug}/users` | `App\Http\Controllers\Api\V1\Auth\AccountOpeningBoundaryController@operator` | platform.customers.lifecycle.manage |
| POST | `admin/amial/invoices/{id}/cancel` | `App\Http\Controllers\Admin\MerchantInvoiceCenterController@cancel` | platform.money.move |
| POST | `admin/amial/kyc/center/accounts/{id}/agent-operating-profile` | `App\Http\Controllers\Admin\UnifiedVerificationCenterController@decideAgent` | platform.approvals.decide platform.customers.freeze platform.customers.kyc.view |
| POST | `admin/amial/kyc/center/accounts/{id}/ai` | `App\Http\Controllers\Admin\KycAiReviewController@run` | platform.customers.freeze platform.customers.kyc.view |
| POST | `admin/amial/kyc/center/accounts/{id}/decision` | `App\Http\Controllers\Admin\UnifiedVerificationCenterController@decide` | platform.approvals.decide platform.customers.kyc.view |
| POST | `admin/amial/kyc/center/accounts/{id}/merchant-verification` | `App\Http\Controllers\Admin\UnifiedVerificationCenterController@decideMerchant` | platform.approvals.decide platform.customers.kyc.view platform.merchants.compliance |
| POST | `admin/amial/kyc/changes/open` | `App\Http\Controllers\Admin\ProfileChangeRequestController@open` | platform.customers.kyc.request |
| POST | `admin/amial/kyc/changes/{id}/decide` | `App\Http\Controllers\Admin\ProfileChangeRequestController@decide` | platform.approvals.decide platform.customers.kyc.view |
| POST | `admin/amial/kyc/documents/{id}/approve` | `App\Http\Controllers\Api\V1\Amial\KycDocumentController@approve` | platform.customers.freeze platform.customers.kyc.view |
| POST | `admin/amial/kyc/documents/{id}/fields` | `App\Http\Controllers\Api\V1\Amial\KycDocumentController@confirmFields` | platform.customers.freeze platform.customers.kyc.view |
| POST | `admin/amial/kyc/documents/{id}/reject` | `App\Http\Controllers\Api\V1\Amial\KycDocumentController@reject` | platform.customers.freeze platform.customers.kyc.view |
| POST | `admin/amial/kyc/documents/{id}/reread` | `App\Http\Controllers\Api\V1\Amial\KycDocumentController@reread` | platform.customers.freeze platform.customers.kyc.view |
| POST | `admin/amial/kyc/residence/{verificationId}/decision` | `App\Http\Controllers\Admin\KycResidenceAdminController@decide` | platform.customers.freeze platform.customers.kyc.view |
| POST | `admin/amial/kyc/restricted/users/{userId}/in-person-verify` | `App\Http\Controllers\Admin\KycRestrictedReviewController@verifyInPerson` | platform.customers.kyc.restricted.decide platform.customers.kyc.restricted.view platform.customers.kyc.view |
| POST | `admin/amial/kyc/users/{id}/activate` | `App\Http\Controllers\Api\V1\Amial\KycDocumentController@activateAccount` | platform.approvals.decide platform.customers.kyc.view |
| POST | `admin/amial/ledger/reconciliation/run` | `App\Http\Controllers\Admin\LedgerCenterController@runReconciliation` | platform.audit.view platform.ops.retry |
| POST | `admin/amial/legal` | `App\Http\Controllers\Admin\LegalTermsController@webStore` | platform.settings.manage |
| POST | `admin/amial/locale` | `Closure` | — |
| POST | `admin/amial/merchant-center/{id}/access` | `App\Http\Controllers\Admin\MerchantCenterController@grantAccess` | platform.merchants.investigate |
| DELETE | `admin/amial/merchant-center/{id}/access/{grantId}` | `App\Http\Controllers\Admin\MerchantCenterController@revokeAccess` | platform.merchants.investigate |
| POST | `admin/amial/merchant-center/{id}/devices/{deviceId}/toggle` | `App\Http\Controllers\Admin\MerchantCenterController@toggleDevice` | platform.customers.freeze |
| POST | `admin/amial/merchant-center/{id}/freeze` | `App\Http\Controllers\Admin\MerchantCenterController@toggleFreeze` | platform.customers.freeze |
| POST | `admin/amial/merchant-center/{id}/note` | `App\Http\Controllers\Admin\MerchantCenterController@addNote` | platform.customers.notes.create platform.customers.view |
| POST | `admin/amial/merchant-center/{id}/plan` | `App\Http\Controllers\Admin\MerchantCenterController@changePlan` | platform.settings.manage |
| POST | `admin/amial/merchant-center/{id}/revoke-sessions` | `App\Http\Controllers\Admin\MerchantCenterController@revokeSessions` | platform.customers.freeze |
| POST | `admin/amial/merchant-center/{id}/risk-tier` | `App\Http\Controllers\Admin\MerchantCenterController@setRiskTier` | platform.merchants.risk |
| POST | `admin/amial/merchant-center/{id}/staff/{posId}/disable` | `App\Http\Controllers\Admin\MerchantCenterController@disableStaff` | platform.customers.freeze |
| POST | `admin/amial/merchant-center/{id}/ticket` | `App\Http\Controllers\Admin\MerchantCenterController@openTicket` | platform.tickets.manage |
| POST | `admin/amial/merchant-payouts/{ulid}/approve` | `App\Http\Controllers\Admin\AdminMerchantPayoutController@approve` | platform.settlements.decide |
| POST | `admin/amial/merchant-payouts/{ulid}/mark-paid` | `App\Http\Controllers\Admin\AdminMerchantPayoutController@markPaid` | platform.money.move |
| POST | `admin/amial/merchant-payouts/{ulid}/reject` | `App\Http\Controllers\Admin\AdminMerchantPayoutController@reject` | platform.settlements.decide |
| POST | `admin/amial/merchants/verification/{id}/approve` | `App\Http\Controllers\Admin\MerchantVerificationAdminController@approve` | platform.approvals.decide |
| POST | `admin/amial/merchants/verification/{id}/identity-lookup` | `App\Http\Controllers\Admin\MerchantVerificationAdminController@lookupIdentity` | platform.merchants.compliance |
| POST | `admin/amial/merchants/verification/{id}/reject` | `App\Http\Controllers\Admin\MerchantVerificationAdminController@reject` | platform.approvals.decide |
| POST | `admin/amial/merchants/verification/{id}/resubmit` | `App\Http\Controllers\Admin\MerchantVerificationAdminController@requestResubmission` | platform.approvals.decide |
| PUT | `admin/amial/merchants/{userId}/tier` | `App\Http\Controllers\Admin\AdminMerchantRiskController@setTier` | platform.merchants.risk |
| POST | `admin/amial/merchants/{userId}/verify` | `App\Http\Controllers\Admin\AdminMerchantRiskController@verify` | platform.merchants.compliance |
| POST | `admin/amial/ops/operators` | `App\Http\Controllers\Admin\OperatorRolesController@store` | platform.staff.manage |
| POST | `admin/amial/ops/pdf-doctor` | `App\Http\Controllers\Admin\OpsConsoleController@pdfDoctor` | platform.ops.retry |
| POST | `admin/amial/ops/retry` | `App\Http\Controllers\Admin\OpsConsoleController@retry` | platform.ops.retry |
| POST | `admin/amial/ops/roles/{userId}` | `App\Http\Controllers\Admin\OperatorRolesController@update` | platform.staff.manage |
| POST | `admin/amial/otp/close-door` | `App\Http\Controllers\Admin\OtpCenterController@closeDoor` | platform.settings.update |
| POST | `admin/amial/otp/numbers` | `App\Http\Controllers\Admin\OtpCenterController@store` | platform.settings.update |
| POST | `admin/amial/otp/numbers/{id}/toggle` | `App\Http\Controllers\Admin\OtpCenterController@toggle` | platform.settings.update |
| POST | `admin/amial/otp/policy` | `App\Http\Controllers\Admin\OtpCenterController@updatePolicy` | platform.settings.update |
| POST | `admin/amial/otp/providers/{channel}/{key}` | `App\Http\Controllers\Admin\OtpCenterController@updateProvider` | platform.settings.update |
| POST | `admin/amial/otp/test-send` | `App\Http\Controllers\Admin\OtpCenterController@testSend` | platform.settings.update |
| POST | `admin/amial/partner-settlements/{id}/approve` | `App\Http\Controllers\Api\V1\Amial\SettlementController@approve` | platform.settlements.decide |
| POST | `admin/amial/partner-settlements/{id}/cancel` | `App\Http\Controllers\Api\V1\Amial\SettlementController@cancel` | platform.settlements.decide |
| POST | `admin/amial/partner-settlements/{id}/complete` | `App\Http\Controllers\Api\V1\Amial\SettlementController@complete` | platform.settlements.decide |
| POST | `admin/amial/partner-settlements/{id}/process` | `App\Http\Controllers\Api\V1\Amial\SettlementController@process` | platform.settlements.decide |
| POST | `admin/amial/partner-settlements/{id}/reject` | `App\Http\Controllers\Api\V1\Amial\SettlementController@reject` | platform.settlements.decide |
| POST | `admin/amial/partner-settlements/{id}/submit` | `App\Http\Controllers\Api\V1\Amial\SettlementController@submit` | platform.settlements.decide |
| POST | `admin/amial/recovery-evidence/{kind}/{reference}` | `App\Http\Controllers\Admin\EvidenceRequestController@store` | platform.recovery.approve |
| POST | `admin/amial/recovery/{ulid}/approve` | `App\Http\Controllers\Admin\AccountRecoveryController@webApprove` | platform.recovery.approve |
| POST | `admin/amial/recovery/{ulid}/reject` | `App\Http\Controllers\Admin\AccountRecoveryController@webReject` | platform.recovery.reject |
| POST | `admin/amial/registration-dossiers` | `App\Http\Controllers\Admin\RegistrationDossierController@store` | platform.registrations.create |
| POST | `admin/amial/reporting-center/digest` | `App\Http\Controllers\Admin\ReportOperationsController@digest` | platform.reports.export platform.reports.view |
| POST | `admin/amial/reporting-center/liquidity-watch` | `App\Http\Controllers\Admin\ReportOperationsController@watch` | platform.reports.view platform.settings.update |
| POST | `admin/amial/reporting-center/match-now` | `App\Http\Controllers\Admin\ReportOperationsController@matchNow` | platform.audit.view platform.ops.retry platform.reports.view |
| POST | `admin/amial/reporting-center/reviews` | `App\Http\Controllers\Admin\ReportOperationsController@review` | platform.reports.view platform.settings.update |
| POST | `admin/amial/runtime-settings` | `App\Http\Controllers\Admin\RuntimeSettingsController@update` | platform.settings.update |
| POST | `admin/amial/runtime-settings/test-alert` | `App\Http\Controllers\Admin\RuntimeSettingsController@testAlert` | platform.settings.update |
| POST | `admin/amial/safe-payments/{ulid}/partial-preview` | `App\Http\Controllers\Admin\AdminSafePaymentController@previewPartial` | platform.disputes.decide platform.transactions.view |
| POST | `admin/amial/saher/findings/{id}/quarantine` | `App\Http\Controllers\Admin\SaherAutoFixController@quarantine` | saher.autofix.quarantine saher.findings.view |
| POST | `admin/amial/saher/findings/{id}/quarantine/unblock` | `App\Http\Controllers\Admin\SaherAutoFixController@release` | saher.autofix.quarantine saher.findings.view |
| POST | `admin/amial/saher/findings/{id}/remediation` | `App\Http\Controllers\Admin\SaherRemediationController@open` | saher.autofix.plan saher.findings.view |
| POST | `admin/amial/saher/findings/{id}/rule` | `App\Http\Controllers\Admin\SaherController@rule` | saher.findings.suppress |
| POST | `admin/amial/saher/scan` | `App\Http\Controllers\Admin\SaherController@scan` | saher.scan.run |
| POST | `admin/amial/sentinel/block` | `App\Http\Controllers\Admin\SentinelDashboardController@block` | platform.security.act |
| POST | `admin/amial/sentinel/policy` | `App\Http\Controllers\Admin\SentinelDashboardController@updatePolicy` | platform.security.act |
| POST | `admin/amial/sentinel/unblock` | `App\Http\Controllers\Admin\SentinelDashboardController@unblock` | platform.security.act |
| POST | `admin/amial/sentinel/whitelist` | `App\Http\Controllers\Admin\SentinelDashboardController@whitelistIp` | platform.security.act |
| POST | `admin/amial/settlements/handovers/{ulid}/confirm` | `App\Http\Controllers\Admin\AdminAgentNetworkController@confirmHandover` | platform.settlements.decide |
| POST | `admin/amial/settlements/handovers/{ulid}/dispute` | `App\Http\Controllers\Admin\AdminAgentNetworkController@disputeHandover` | platform.settlements.decide |
| POST | `admin/amial/settlements/{ulid}/approve` | `App\Http\Controllers\Admin\AdminAgentNetworkController@approveSettlement` | platform.settlements.decide |
| POST | `admin/amial/surface/bill-providers/{id}/configure` | `App\Http\Controllers\Admin\AdminSurfaceController@configureBillProvider` | platform.settings.update |
| POST | `admin/amial/surface/bill-providers/{id}/refresh` | `App\Http\Controllers\Admin\AdminSurfaceController@refreshBillProvider` | platform.settings.update |
| POST | `admin/amial/surface/bill-providers/{id}/services/{serviceId?}` | `App\Http\Controllers\Admin\AdminSurfaceController@saveBillServiceRouting` | platform.settings.update |
| POST | `admin/amial/surface/bill-providers/{id}/toggle` | `App\Http\Controllers\Admin\AdminSurfaceController@toggleBillProvider` | platform.settings.update |
| POST | `admin/amial/surface/funds/{id}/status` | `App\Http\Controllers\Admin\AdminSurfaceController@updateFundStatus` | platform.money.move |
| POST | `admin/amial/surface/payment-requests/{id}/cancel` | `App\Http\Controllers\Admin\AdminSurfaceController@cancelPaymentRequest` | platform.money.move |
| POST | `admin/amial/system/errors/{id}` | `App\Http\Controllers\Admin\SystemHealthController@updateError` | platform.ops.retry |
| POST | `admin/amial/system/errors/{id}/retry-backup` | `App\Http\Controllers\Admin\SystemHealthController@retryBackup` | platform.ops.retry |
| POST | `admin/amial/system/health/run-check` | `App\Http\Controllers\Admin\SystemHealthController@runCheck` | platform.ops.retry |
| POST | `admin/amial/system/muwathaq/dispatch-pending` | `App\Http\Controllers\Admin\SystemHealthController@dispatchMuwathaq` | platform.ops.retry |
| POST | `admin/amial/vault/exports` | `App\Http\Controllers\Admin\AdminVaultController@requestExport` | platform.vault.export.request |
| POST | `admin/amial/vault/integrity-run` | `App\Http\Controllers\Admin\AdminVaultController@runIntegrity` | platform.vault.integrity.run |
| POST | `admin/amial/vault/legal-holds` | `App\Http\Controllers\Admin\AdminVaultController@requestLegalHold` | platform.vault.legal_hold.request |
| POST | `admin/amial/vault/legal-holds/{id}/release` | `App\Http\Controllers\Admin\AdminVaultController@requestReleaseLegalHold` | platform.vault.legal_hold.request |
| POST | `admin/amial/verticals` | `App\Http\Controllers\Admin\VerticalCenterController@store` | platform.settings.manage |
| POST | `admin/amial/verticals/{code}` | `App\Http\Controllers\Admin\VerticalCenterController@update` | platform.settings.manage |
| DELETE | `admin/amial/verticals/{code}` | `App\Http\Controllers\Admin\VerticalCenterController@destroy` | platform.settings.manage |
| POST | `admin/amial/verticals/{code}/toggle` | `App\Http\Controllers\Admin\VerticalCenterController@toggle` | platform.settings.manage |
| POST | `admin/amial/whatsapp/limits` | `App\Http\Controllers\Admin\WhatsappLimitController@save` | platform.settings.update |
| POST | `admin/amial/zone/assign` | `App\Http\Controllers\Admin\AdminZoneController@assign` | platform.zones.override |
| POST | `admin/amial/zone/assign-from-kyc` | `App\Http\Controllers\Admin\AdminZoneController@assignFromKyc` | platform.zones.assign |
| POST | `admin/amial/zones/update` | `App\Http\Controllers\Admin\ZoneManagementController@update` | platform.zones.policy.update |
| POST | `admin/auth/change-pin` | `App\Http\Controllers\Admin\Auth\ChangeLoginPinController@update` | — |
| POST | `admin/auth/login` | `App\Http\Controllers\Admin\Auth\LoginController@submit` | — |
| POST | `admin/auth/two-factor` | `App\Http\Controllers\Admin\Auth\TwoFactorChallengeController@verify` | — |
| DELETE | `admin/banner/delete/{id}` | `App\Http\Controllers\Admin\BannerController@delete` | platform.settings.update |
| POST | `admin/banner/status/{id}` | `App\Http\Controllers\Admin\BannerController@status` | platform.settings.update |
| POST | `admin/banner/store` | `App\Http\Controllers\Admin\BannerController@store` | platform.settings.update |
| POST | `admin/banner/update/{id}` | `App\Http\Controllers\Admin\BannerController@update` | platform.settings.update |
| POST | `admin/blog/category/delete/{id}` | `App\Http\Controllers\Admin\BlogCategoryController@delete` | platform.settings.update |
| POST | `admin/blog/category/store` | `App\Http\Controllers\Admin\BlogCategoryController@store` | platform.settings.update |
| POST | `admin/blog/category/update/{id}` | `App\Http\Controllers\Admin\BlogCategoryController@update` | platform.settings.update |
| PUT | `admin/business-settings/charge-setup` | `App\Http\Controllers\Admin\BusinessSettingsController@chargeSetupUpdate` | platform.fees.update platform.settings.update |
| POST | `admin/business-settings/disputes-reason-time-update` | `App\Http\Controllers\Admin\DisputeController@disputesReasonTimeUpdate` | platform.settings.update |
| POST | `admin/business-settings/language/add-new` | `App\Http\Controllers\Admin\LanguageController@store` | platform.settings.update |
| POST | `admin/business-settings/language/remove-key/{lang}` | `App\Http\Controllers\Admin\LanguageController@translateKeyRemove` | platform.settings.update |
| POST | `admin/business-settings/language/translate-submit/{lang}` | `App\Http\Controllers\Admin\LanguageController@translateSubmit` | platform.settings.update |
| POST | `admin/business-settings/language/update` | `App\Http\Controllers\Admin\LanguageController@update` | platform.settings.update |
| POST | `admin/business-settings/language/update-default-status` | `App\Http\Controllers\Admin\LanguageController@updateDefaultStatus` | platform.settings.update |
| POST | `admin/business-settings/language/update-status` | `App\Http\Controllers\Admin\LanguageController@updateStatus` | platform.settings.update |
| POST | `admin/business-settings/mail-config-status` | `App\Http\Controllers\Admin\BusinessSettingsController@mailConfigStatus` | platform.settings.update |
| POST | `admin/business-settings/mail-config-update` | `App\Http\Controllers\Admin\BusinessSettingsController@mailConfigUpdate` | platform.settings.update |
| POST | `admin/business-settings/otp-setup-update` | `App\Http\Controllers\Admin\BusinessSettingsController@otpSetupUpdate` | platform.settings.update |
| POST | `admin/business-settings/recaptcha-update` | `App\Http\Controllers\Admin\BusinessSettingsController@recaptchaUpdate` | platform.settings.update |
| POST | `admin/business-settings/report-disputes-status` | `App\Http\Controllers\Admin\DisputeController@disputesReasonSettingsStatus` | platform.settings.update |
| POST | `admin/business-settings/system-feature-update` | `App\Http\Controllers\Admin\BusinessSettingsController@systemFeatureUpdate` | platform.settings.update |
| POST | `admin/business-settings/test-fcm` | `App\Http\Controllers\Admin\BusinessSettingsController@testFcm` | platform.settings.update |
| POST | `admin/business-settings/transaction-limits/{transaction_type}` | `App\Http\Controllers\Admin\BusinessSettingsController@transactionLimitsUpdate` | platform.settings.update |
| POST | `admin/business-settings/update-business-setting-data` | `App\Http\Controllers\Admin\BusinessSettingsController@updateBusinessSettingData` | platform.settings.update |
| POST | `admin/business-settings/update-fcm` | `App\Http\Controllers\Admin\BusinessSettingsController@updateFcm` | platform.settings.update |
| POST | `admin/business-settings/update-fcm-messages` | `App\Http\Controllers\Admin\BusinessSettingsController@updateFcmMessages` | platform.settings.update |
| POST | `admin/business-settings/update-setup` | `App\Http\Controllers\Admin\BusinessSettingsController@businessSetup` | platform.settings.update |
| POST | `admin/disputes/change-status` | `App\Http\Controllers\Admin\DisputeController@changeStatus` | platform.disputes.decide |
| POST | `admin/faq/category/delete/{id}` | `App\Http\Controllers\Admin\FAQCategoryController@delete` | platform.settings.update |
| POST | `admin/faq/category/store` | `App\Http\Controllers\Admin\FAQCategoryController@store` | platform.settings.update |
| POST | `admin/faq/category/update/{id}` | `App\Http\Controllers\Admin\FAQCategoryController@update` | platform.settings.update |
| DELETE | `admin/faq/delete/{id}` | `App\Http\Controllers\Admin\FAQController@delete` | platform.settings.update |
| POST | `admin/faq/status/{id}/{status}` | `App\Http\Controllers\Admin\FAQController@status` | platform.settings.update |
| POST | `admin/faq/store` | `App\Http\Controllers\Admin\FAQController@store` | platform.settings.update |
| POST | `admin/faq/update-download` | `App\Http\Controllers\Admin\FAQController@updateDownload` | platform.settings.update |
| POST | `admin/faq/update/{id}` | `App\Http\Controllers\Admin\FAQController@update` | platform.settings.update |
| POST | `admin/maintenance/{key}/disable` | `App\Http\Controllers\Api\V1\Amial\MaintenanceController@disable` | platform.settings.update |
| POST | `admin/maintenance/{key}/enable` | `App\Http\Controllers\Api\V1\Amial\MaintenanceController@enable` | platform.settings.update |
| POST | `admin/merchant-config/merchant-payment-otp-verification-update` | `App\Http\Controllers\Admin\BusinessSettingsController@merchantPaymentOtpUpdate` | platform.settings.update |
| POST | `admin/merchant-config/settings-update` | `App\Http\Controllers\Admin\BusinessSettingsController@merchantSettingUpdate` | platform.settings.update |
| DELETE | `admin/notification/delete/{id}` | `App\Http\Controllers\Admin\NotificationController@delete` | platform.settings.update |
| POST | `admin/notification/status/{id}/{status}` | `App\Http\Controllers\Admin\NotificationController@status` | platform.settings.update |
| POST | `admin/notification/store` | `App\Http\Controllers\Admin\NotificationController@store` | platform.settings.update |
| POST | `admin/notification/update/{id}` | `App\Http\Controllers\Admin\NotificationController@update` | platform.settings.update |
| POST | `admin/settings` | `App\Http\Controllers\Admin\DashboardController@settingsUpdate` | platform.settings.update |
| POST | `admin/settings-password` | `App\Http\Controllers\Admin\DashboardController@settingsPasswordUpdate` | — |
| POST | `admin/support-center/approvals/{id}/approve` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@approveRequest` | platform.approvals.decide |
| POST | `admin/support-center/approvals/{id}/reject` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@rejectRequest` | platform.approvals.decide |
| POST | `admin/support-center/customers/{id}/freeze` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@freeze` | platform.customers.freeze |
| POST | `admin/support-center/customers/{id}/require-kyc` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@requireKyc` | platform.customers.freeze |
| POST | `admin/support-center/customers/{id}/reset-pin` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@resetPin` | platform.customers.reset_pin |
| POST | `admin/support-center/customers/{id}/revoke-sessions` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@revokeSessions` | platform.customers.sessions |
| POST | `admin/support-center/devices/{deviceRowId}/block` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@blockDevice` | platform.customers.sessions |
| POST | `admin/support-center/insider/alerts/{id}/ack` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@acknowledgeAlert` | platform.approvals.decide |
| POST | `admin/support-center/tickets` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@createTicket` | platform.tickets.manage |
| POST | `admin/support-center/tickets/{id}/note` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@addTicketNote` | platform.tickets.manage |
| POST | `admin/support-center/tickets/{id}/update` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@updateTicket` | platform.tickets.manage |
| POST | `admin/support-center/wrong-transfer/open` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@openWrongTransferClaim` | platform.wrong_transfer.claim.open |
| POST | `admin/support-center/wrong-transfer/{ulid}/reject` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@rejectWrongTransferClaim` | platform.disputes.decide |
| POST | `admin/support-center/wrong-transfer/{ulid}/resolve` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@resolveWrongTransferClaim` | platform.disputes.decide |

## إجراءات إدارية بلا صلاحية `platform:` ظاهرة

- `POST admin/amial/2fa/confirm` — `App\Http\Controllers\Admin\Admin2FAController@confirm`
- `POST admin/amial/2fa/disable` — `App\Http\Controllers\Admin\Admin2FAController@disable`
- `POST admin/amial/2fa/regenerate-recovery-codes` — `App\Http\Controllers\Admin\Admin2FAController@regenerateRecoveryCodes`
- `POST admin/amial/2fa/setup` — `App\Http\Controllers\Admin\Admin2FAController@setup`
- `POST admin/amial/locale` — `Closure`
- `POST admin/auth/change-pin` — `App\Http\Controllers\Admin\Auth\ChangeLoginPinController@update`
- `POST admin/auth/login` — `App\Http\Controllers\Admin\Auth\LoginController@submit`
- `POST admin/auth/two-factor` — `App\Http\Controllers\Admin\Auth\TwoFactorChallengeController@verify`
- `POST admin/settings-password` — `App\Http\Controllers\Admin\DashboardController@settingsPasswordUpdate`
