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
| POST | `admin/amial/agents/{userId}/approve` | `App\Http\Controllers\Admin\AdminAgentNetworkController@approve` | — |
| PUT | `admin/amial/agents/{userId}/limits` | `App\Http\Controllers\Admin\AdminAgentNetworkController@updateLimits` | — |
| POST | `admin/amial/agents/{userId}/suspend` | `App\Http\Controllers\Admin\AdminAgentNetworkController@suspend` | — |
| POST | `admin/amial/aml/alerts/{ulid}/resolve` | `App\Http\Controllers\Admin\AdminAmlController@resolveAlert` | — |
| POST | `admin/amial/aml/flagged/{ulid}/approve` | `App\Http\Controllers\Admin\AdminAmlController@approveFlagged` | — |
| POST | `admin/amial/aml/flagged/{ulid}/reject` | `App\Http\Controllers\Admin\AdminAmlController@rejectFlagged` | — |
| POST | `admin/amial/aml/investigations` | `App\Http\Controllers\Admin\AdminAmlController@openInvestigation` | — |
| POST | `admin/amial/aml/investigations/{id}/action` | `App\Http\Controllers\Admin\AdminAmlController@investigationAction` | — |
| POST | `admin/amial/aml/investigations/{id}/close` | `App\Http\Controllers\Admin\AdminAmlController@closeInvestigation` | — |
| POST | `admin/amial/aml/investigations/{id}/evidence` | `App\Http\Controllers\Admin\AdminAmlController@investigationEvidence` | — |
| POST | `admin/amial/aml/investigations/{id}/reopen` | `App\Http\Controllers\Admin\AdminAmlController@reopenInvestigation` | — |
| POST | `admin/amial/aml/investigations/{id}/str` | `App\Http\Controllers\Admin\AdminAmlController@generateStr` | — |
| POST | `admin/amial/aml/reports/ctr` | `App\Http\Controllers\Admin\AdminAmlController@generateCtr` | — |
| POST | `admin/amial/aml/reports/{id}/submit` | `App\Http\Controllers\Admin\AdminAmlController@submitReport` | — |
| PATCH | `admin/amial/aml/rules/{id}` | `App\Http\Controllers\Admin\AdminAmlController@updateRule` | — |
| POST | `admin/amial/aml/rules/{id}/toggle` | `App\Http\Controllers\Admin\AdminAmlController@toggleRule` | — |
| POST | `admin/amial/aml/sanctions/{id}/review` | `App\Http\Controllers\Admin\AdminAmlController@reviewSanction` | — |
| POST | `admin/amial/aml/users/{userId}/override` | `App\Http\Controllers\Admin\AdminAmlController@setUserOverride` | — |
| POST | `admin/amial/catalog` | `App\Http\Controllers\Admin\ProductCatalogCenterController@store` | — |
| POST | `admin/amial/catalog/images` | `App\Http\Controllers\Admin\ProductCatalogCenterController@uploadImage` | — |
| POST | `admin/amial/catalog/import` | `App\Http\Controllers\Admin\ProductCatalogCenterController@import` | — |
| POST | `admin/amial/catalog/{id}/review` | `App\Http\Controllers\Admin\ProductCatalogCenterController@review` | — |
| POST | `admin/amial/charity/campaigns/{ulid}/approve` | `App\Http\Controllers\Admin\AdminCharityController@approveCampaign` | — |
| POST | `admin/amial/charity/campaigns/{ulid}/archive` | `App\Http\Controllers\Admin\AdminCharityController@archiveCampaign` | — |
| POST | `admin/amial/charity/campaigns/{ulid}/cancel` | `App\Http\Controllers\Admin\AdminCharityController@cancelCampaign` | — |
| POST | `admin/amial/charity/campaigns/{ulid}/close` | `App\Http\Controllers\Admin\AdminCharityController@closeCampaign` | — |
| POST | `admin/amial/charity/campaigns/{ulid}/delete` | `App\Http\Controllers\Admin\AdminCharityController@deleteCampaign` | — |
| POST | `admin/amial/charity/campaigns/{ulid}/pause` | `App\Http\Controllers\Admin\AdminCharityController@pauseCampaign` | — |
| POST | `admin/amial/charity/campaigns/{ulid}/reject` | `App\Http\Controllers\Admin\AdminCharityController@rejectCampaign` | — |
| POST | `admin/amial/charity/campaigns/{ulid}/submit` | `App\Http\Controllers\Admin\AdminCharityController@submitCampaignDraft` | — |
| POST | `admin/amial/charity/donations/{ulid}/refund` | `App\Http\Controllers\Admin\AdminCharityController@refundDonation` | — |
| POST | `admin/amial/charity/organizations` | `App\Http\Controllers\Admin\AdminCharityController@createOrg` | — |
| POST | `admin/amial/charity/organizations/{orgUlid}/campaigns` | `App\Http\Controllers\Admin\AdminCharityController@createCampaign` | — |
| POST | `admin/amial/charity/organizations/{ulid}/reject` | `App\Http\Controllers\Admin\AdminCharityController@rejectOrg` | — |
| POST | `admin/amial/charity/organizations/{ulid}/suspend` | `App\Http\Controllers\Admin\AdminCharityController@suspendOrg` | — |
| POST | `admin/amial/charity/organizations/{ulid}/verify` | `App\Http\Controllers\Admin\AdminCharityController@verifyOrg` | — |
| POST | `admin/amial/charity/settlements/generate` | `App\Http\Controllers\Admin\AdminCharityController@generateSettlement` | — |
| POST | `admin/amial/charity/settlements/{ulid}/payout` | `App\Http\Controllers\Admin\AdminCharityController@payoutSettlement` | — |
| POST | `admin/amial/charity/settlements/{ulid}/transferred` | `App\Http\Controllers\Admin\AdminCharityController@markTransferred` | — |
| POST | `admin/amial/charity/uploads` | `App\Http\Controllers\Admin\AdminCharityController@uploadImage` | — |
| POST | `admin/amial/control-center/approvals/{id}` | `App\Http\Controllers\Admin\ControlCenterController@decide` | — |
| POST | `admin/amial/control-center/approvals/{id}/cancel` | `App\Http\Controllers\Admin\ControlCenterController@cancel` | — |
| POST | `admin/amial/control-center/features/{key}` | `App\Http\Controllers\Admin\ControlCenterController@change` | — |
| POST | `admin/amial/customer/{id}/action` | `App\Http\Controllers\Admin\CustomerCenterController@act` | — |
| POST | `admin/amial/email-center/challenges/{challengeId}/revoke` | `App\Http\Controllers\Admin\EmailVerificationCenterController@revoke` | — |
| POST | `admin/amial/entitlements/matrix` | `App\Http\Controllers\Admin\EntitlementCenterController@setCell` | — |
| DELETE | `admin/amial/entitlements/matrix` | `App\Http\Controllers\Admin\EntitlementCenterController@resetCell` | — |
| POST | `admin/amial/entitlements/merchants/{id}/override` | `App\Http\Controllers\Admin\EntitlementCenterController@setOverride` | — |
| DELETE | `admin/amial/entitlements/merchants/{id}/override/{overrideId}` | `App\Http\Controllers\Admin\EntitlementCenterController@removeOverride` | — |
| POST | `admin/amial/evidence-requests/{kind}/{reference}` | `App\Http\Controllers\Admin\EvidenceRequestController@store` | — |
| POST | `admin/amial/fees` | `App\Http\Controllers\Admin\FeeSchemeController@webStore` | — |
| POST | `admin/amial/fees/profit/distribution` | `App\Http\Controllers\Admin\FeeSchemeController@requestProfitDistribution` | — |
| POST | `admin/amial/fees/profit/payment-record` | `App\Http\Controllers\Admin\FeeSchemeController@recordProfitPayment` | — |
| POST | `admin/amial/fees/simulate` | `App\Http\Controllers\Admin\FeeSchemeController@simulate` | — |
| POST | `admin/amial/fees/{id}/deactivate` | `App\Http\Controllers\Admin\FeeSchemeController@webDeactivate` | — |
| POST | `admin/amial/fx/rates` | `App\Http\Controllers\Admin\FxRateController@save` | — |
| POST | `admin/amial/hub/agents/{id}/credit` | `App\Http\Controllers\Admin\AdminHubController@agentCredit` | — |
| POST | `admin/amial/hub/limits/tiers/{tier}` | `App\Http\Controllers\Admin\UserLimitCenterController@updateTierPolicy` | — |
| POST | `admin/amial/hub/limits/users/{userId}` | `App\Http\Controllers\Admin\UserLimitCenterController@update` | — |
| POST | `admin/amial/hub/plans` | `App\Http\Controllers\Admin\PlanCatalogController@store` | — |
| POST | `admin/amial/hub/plans/{plan}` | `App\Http\Controllers\Admin\PlanCatalogController@update` | — |
| POST | `admin/amial/hub/plans/{plan}/toggle` | `App\Http\Controllers\Admin\PlanCatalogController@toggle` | — |
| POST | `admin/amial/hub/settings/flag` | `App\Http\Controllers\Admin\AdminHubController@settingsToggle` | — |
| POST | `admin/amial/hub/settlements/{ulid}/approve` | `App\Http\Controllers\Admin\AdminHubController@settlementApprove` | — |
| POST | `admin/amial/hub/settlements/{ulid}/reject` | `App\Http\Controllers\Admin\AdminHubController@settlementReject` | — |
| POST | `admin/amial/hub/staff/{id}/toggle-active` | `App\Http\Controllers\Admin\AdminHubController@staffToggle` | — |
| POST | `admin/amial/hub/subscriptions/{merchantId}/extend` | `App\Http\Controllers\Admin\AdminHubController@subsExtend` | — |
| POST | `admin/amial/hub/subscriptions/{merchantId}/plan` | `App\Http\Controllers\Admin\AdminHubController@subsChangePlan` | — |
| POST | `admin/amial/hub/transfer` | `App\Http\Controllers\Admin\AdminHubController@transfer` | — |
| POST | `admin/amial/hub/users/{id}/documents` | `App\Http\Controllers\Admin\AdminHubController@uploadDocument` | — |
| POST | `admin/amial/hub/users/{id}/kyc` | `App\Http\Controllers\Admin\AdminHubController@kycStatus` | — |
| POST | `admin/amial/hub/users/{id}/profile` | `App\Http\Controllers\Admin\AdminHubController@updateProfile` | — |
| POST | `admin/amial/hub/users/{id}/toggle-active` | `App\Http\Controllers\Admin\AdminHubController@toggleActive` | — |
| POST | `admin/amial/hub/zones/operational-policy` | `App\Http\Controllers\Admin\ZoneControlController@updateOperationalPolicy` | — |
| POST | `admin/amial/hub/zones/users/{id}/reassign` | `App\Http\Controllers\Admin\ZoneControlController@reassign` | — |
| POST | `admin/amial/hub/{slug}/users` | `App\Http\Controllers\Api\V1\Auth\AccountOpeningBoundaryController@operator` | — |
| POST | `admin/amial/invoices/{id}/cancel` | `App\Http\Controllers\Admin\MerchantInvoiceCenterController@cancel` | — |
| POST | `admin/amial/kyc/center/accounts/{id}/agent-operating-profile` | `App\Http\Controllers\Admin\UnifiedVerificationCenterController@decideAgent` | — |
| POST | `admin/amial/kyc/center/accounts/{id}/ai` | `App\Http\Controllers\Admin\KycAiReviewController@run` | — |
| POST | `admin/amial/kyc/center/accounts/{id}/decision` | `App\Http\Controllers\Admin\UnifiedVerificationCenterController@decide` | — |
| POST | `admin/amial/kyc/center/accounts/{id}/merchant-verification` | `App\Http\Controllers\Admin\UnifiedVerificationCenterController@decideMerchant` | — |
| POST | `admin/amial/kyc/changes/open` | `App\Http\Controllers\Admin\ProfileChangeRequestController@open` | — |
| POST | `admin/amial/kyc/changes/{id}/decide` | `App\Http\Controllers\Admin\ProfileChangeRequestController@decide` | — |
| POST | `admin/amial/kyc/documents/{id}/approve` | `App\Http\Controllers\Api\V1\Amial\KycDocumentController@approve` | — |
| POST | `admin/amial/kyc/documents/{id}/fields` | `App\Http\Controllers\Api\V1\Amial\KycDocumentController@confirmFields` | — |
| POST | `admin/amial/kyc/documents/{id}/reject` | `App\Http\Controllers\Api\V1\Amial\KycDocumentController@reject` | — |
| POST | `admin/amial/kyc/documents/{id}/reread` | `App\Http\Controllers\Api\V1\Amial\KycDocumentController@reread` | — |
| POST | `admin/amial/kyc/residence/{verificationId}/decision` | `App\Http\Controllers\Admin\KycResidenceAdminController@decide` | — |
| POST | `admin/amial/kyc/restricted/users/{userId}/in-person-verify` | `App\Http\Controllers\Admin\KycRestrictedReviewController@verifyInPerson` | — |
| POST | `admin/amial/kyc/users/{id}/activate` | `App\Http\Controllers\Api\V1\Amial\KycDocumentController@activateAccount` | — |
| POST | `admin/amial/ledger/reconciliation/run` | `App\Http\Controllers\Admin\LedgerCenterController@runReconciliation` | — |
| POST | `admin/amial/legal` | `App\Http\Controllers\Admin\LegalTermsController@webStore` | — |
| POST | `admin/amial/locale` | `Closure` | — |
| POST | `admin/amial/merchant-center/{id}/access` | `App\Http\Controllers\Admin\MerchantCenterController@grantAccess` | — |
| DELETE | `admin/amial/merchant-center/{id}/access/{grantId}` | `App\Http\Controllers\Admin\MerchantCenterController@revokeAccess` | — |
| POST | `admin/amial/merchant-center/{id}/devices/{deviceId}/toggle` | `App\Http\Controllers\Admin\MerchantCenterController@toggleDevice` | — |
| POST | `admin/amial/merchant-center/{id}/freeze` | `App\Http\Controllers\Admin\MerchantCenterController@toggleFreeze` | — |
| POST | `admin/amial/merchant-center/{id}/note` | `App\Http\Controllers\Admin\MerchantCenterController@addNote` | — |
| POST | `admin/amial/merchant-center/{id}/plan` | `App\Http\Controllers\Admin\MerchantCenterController@changePlan` | — |
| POST | `admin/amial/merchant-center/{id}/revoke-sessions` | `App\Http\Controllers\Admin\MerchantCenterController@revokeSessions` | — |
| POST | `admin/amial/merchant-center/{id}/risk-tier` | `App\Http\Controllers\Admin\MerchantCenterController@setRiskTier` | — |
| POST | `admin/amial/merchant-center/{id}/staff/{posId}/disable` | `App\Http\Controllers\Admin\MerchantCenterController@disableStaff` | — |
| POST | `admin/amial/merchant-center/{id}/ticket` | `App\Http\Controllers\Admin\MerchantCenterController@openTicket` | — |
| POST | `admin/amial/merchant-payouts/{ulid}/approve` | `App\Http\Controllers\Admin\AdminMerchantPayoutController@approve` | — |
| POST | `admin/amial/merchant-payouts/{ulid}/mark-paid` | `App\Http\Controllers\Admin\AdminMerchantPayoutController@markPaid` | — |
| POST | `admin/amial/merchant-payouts/{ulid}/reject` | `App\Http\Controllers\Admin\AdminMerchantPayoutController@reject` | — |
| POST | `admin/amial/merchants/verification/{id}/approve` | `App\Http\Controllers\Admin\MerchantVerificationAdminController@approve` | — |
| POST | `admin/amial/merchants/verification/{id}/identity-lookup` | `App\Http\Controllers\Admin\MerchantVerificationAdminController@lookupIdentity` | — |
| POST | `admin/amial/merchants/verification/{id}/reject` | `App\Http\Controllers\Admin\MerchantVerificationAdminController@reject` | — |
| POST | `admin/amial/merchants/verification/{id}/resubmit` | `App\Http\Controllers\Admin\MerchantVerificationAdminController@requestResubmission` | — |
| PUT | `admin/amial/merchants/{userId}/tier` | `App\Http\Controllers\Admin\AdminMerchantRiskController@setTier` | — |
| POST | `admin/amial/merchants/{userId}/verify` | `App\Http\Controllers\Admin\AdminMerchantRiskController@verify` | — |
| POST | `admin/amial/ops/operators` | `App\Http\Controllers\Admin\OperatorRolesController@store` | — |
| POST | `admin/amial/ops/pdf-doctor` | `App\Http\Controllers\Admin\OpsConsoleController@pdfDoctor` | — |
| POST | `admin/amial/ops/retry` | `App\Http\Controllers\Admin\OpsConsoleController@retry` | — |
| POST | `admin/amial/ops/roles/{userId}` | `App\Http\Controllers\Admin\OperatorRolesController@update` | — |
| POST | `admin/amial/otp/close-door` | `App\Http\Controllers\Admin\OtpCenterController@closeDoor` | — |
| POST | `admin/amial/otp/numbers` | `App\Http\Controllers\Admin\OtpCenterController@store` | — |
| POST | `admin/amial/otp/numbers/{id}/toggle` | `App\Http\Controllers\Admin\OtpCenterController@toggle` | — |
| POST | `admin/amial/otp/policy` | `App\Http\Controllers\Admin\OtpCenterController@updatePolicy` | — |
| POST | `admin/amial/otp/providers/{channel}/{key}` | `App\Http\Controllers\Admin\OtpCenterController@updateProvider` | — |
| POST | `admin/amial/otp/test-send` | `App\Http\Controllers\Admin\OtpCenterController@testSend` | — |
| POST | `admin/amial/partner-settlements/{id}/approve` | `App\Http\Controllers\Api\V1\Amial\SettlementController@approve` | — |
| POST | `admin/amial/partner-settlements/{id}/cancel` | `App\Http\Controllers\Api\V1\Amial\SettlementController@cancel` | — |
| POST | `admin/amial/partner-settlements/{id}/complete` | `App\Http\Controllers\Api\V1\Amial\SettlementController@complete` | — |
| POST | `admin/amial/partner-settlements/{id}/process` | `App\Http\Controllers\Api\V1\Amial\SettlementController@process` | — |
| POST | `admin/amial/partner-settlements/{id}/reject` | `App\Http\Controllers\Api\V1\Amial\SettlementController@reject` | — |
| POST | `admin/amial/partner-settlements/{id}/submit` | `App\Http\Controllers\Api\V1\Amial\SettlementController@submit` | — |
| POST | `admin/amial/recovery-evidence/{kind}/{reference}` | `App\Http\Controllers\Admin\EvidenceRequestController@store` | — |
| POST | `admin/amial/recovery/{ulid}/approve` | `App\Http\Controllers\Admin\AccountRecoveryController@webApprove` | — |
| POST | `admin/amial/recovery/{ulid}/reject` | `App\Http\Controllers\Admin\AccountRecoveryController@webReject` | — |
| POST | `admin/amial/registration-dossiers` | `App\Http\Controllers\Admin\RegistrationDossierController@store` | — |
| POST | `admin/amial/reporting-center/digest` | `App\Http\Controllers\Admin\ReportOperationsController@digest` | — |
| POST | `admin/amial/reporting-center/liquidity-watch` | `App\Http\Controllers\Admin\ReportOperationsController@watch` | — |
| POST | `admin/amial/reporting-center/match-now` | `App\Http\Controllers\Admin\ReportOperationsController@matchNow` | — |
| POST | `admin/amial/reporting-center/reviews` | `App\Http\Controllers\Admin\ReportOperationsController@review` | — |
| POST | `admin/amial/runtime-settings` | `App\Http\Controllers\Admin\RuntimeSettingsController@update` | — |
| POST | `admin/amial/runtime-settings/test-alert` | `App\Http\Controllers\Admin\RuntimeSettingsController@testAlert` | — |
| POST | `admin/amial/safe-payments/{ulid}/partial-preview` | `App\Http\Controllers\Admin\AdminSafePaymentController@previewPartial` | — |
| POST | `admin/amial/saher/findings/{id}/quarantine` | `App\Http\Controllers\Admin\SaherAutoFixController@quarantine` | — |
| POST | `admin/amial/saher/findings/{id}/quarantine/unblock` | `App\Http\Controllers\Admin\SaherAutoFixController@release` | — |
| POST | `admin/amial/saher/findings/{id}/remediation` | `App\Http\Controllers\Admin\SaherRemediationController@open` | — |
| POST | `admin/amial/saher/findings/{id}/rule` | `App\Http\Controllers\Admin\SaherController@rule` | — |
| POST | `admin/amial/saher/scan` | `App\Http\Controllers\Admin\SaherController@scan` | — |
| POST | `admin/amial/sentinel/block` | `App\Http\Controllers\Admin\SentinelDashboardController@block` | — |
| POST | `admin/amial/sentinel/policy` | `App\Http\Controllers\Admin\SentinelDashboardController@updatePolicy` | — |
| POST | `admin/amial/sentinel/unblock` | `App\Http\Controllers\Admin\SentinelDashboardController@unblock` | — |
| POST | `admin/amial/sentinel/whitelist` | `App\Http\Controllers\Admin\SentinelDashboardController@whitelistIp` | — |
| POST | `admin/amial/settlements/handovers/{ulid}/confirm` | `App\Http\Controllers\Admin\AdminAgentNetworkController@confirmHandover` | — |
| POST | `admin/amial/settlements/handovers/{ulid}/dispute` | `App\Http\Controllers\Admin\AdminAgentNetworkController@disputeHandover` | — |
| POST | `admin/amial/settlements/{ulid}/approve` | `App\Http\Controllers\Admin\AdminAgentNetworkController@approveSettlement` | — |
| POST | `admin/amial/surface/bill-providers/{id}/configure` | `App\Http\Controllers\Admin\AdminSurfaceController@configureBillProvider` | — |
| POST | `admin/amial/surface/bill-providers/{id}/refresh` | `App\Http\Controllers\Admin\AdminSurfaceController@refreshBillProvider` | — |
| POST | `admin/amial/surface/bill-providers/{id}/services/{serviceId?}` | `App\Http\Controllers\Admin\AdminSurfaceController@saveBillServiceRouting` | — |
| POST | `admin/amial/surface/bill-providers/{id}/toggle` | `App\Http\Controllers\Admin\AdminSurfaceController@toggleBillProvider` | — |
| POST | `admin/amial/surface/funds/{id}/status` | `App\Http\Controllers\Admin\AdminSurfaceController@updateFundStatus` | — |
| POST | `admin/amial/surface/payment-requests/{id}/cancel` | `App\Http\Controllers\Admin\AdminSurfaceController@cancelPaymentRequest` | — |
| POST | `admin/amial/system/errors/{id}` | `App\Http\Controllers\Admin\SystemHealthController@updateError` | — |
| POST | `admin/amial/system/errors/{id}/retry-backup` | `App\Http\Controllers\Admin\SystemHealthController@retryBackup` | — |
| POST | `admin/amial/system/health/run-check` | `App\Http\Controllers\Admin\SystemHealthController@runCheck` | — |
| POST | `admin/amial/system/muwathaq/dispatch-pending` | `App\Http\Controllers\Admin\SystemHealthController@dispatchMuwathaq` | — |
| POST | `admin/amial/vault/exports` | `App\Http\Controllers\Admin\AdminVaultController@requestExport` | — |
| POST | `admin/amial/vault/integrity-run` | `App\Http\Controllers\Admin\AdminVaultController@runIntegrity` | — |
| POST | `admin/amial/vault/legal-holds` | `App\Http\Controllers\Admin\AdminVaultController@requestLegalHold` | — |
| POST | `admin/amial/vault/legal-holds/{id}/release` | `App\Http\Controllers\Admin\AdminVaultController@requestReleaseLegalHold` | — |
| POST | `admin/amial/verticals` | `App\Http\Controllers\Admin\VerticalCenterController@store` | — |
| POST | `admin/amial/verticals/{code}` | `App\Http\Controllers\Admin\VerticalCenterController@update` | — |
| DELETE | `admin/amial/verticals/{code}` | `App\Http\Controllers\Admin\VerticalCenterController@destroy` | — |
| POST | `admin/amial/verticals/{code}/toggle` | `App\Http\Controllers\Admin\VerticalCenterController@toggle` | — |
| POST | `admin/amial/whatsapp/limits` | `App\Http\Controllers\Admin\WhatsappLimitController@save` | — |
| POST | `admin/amial/zone/assign` | `App\Http\Controllers\Admin\AdminZoneController@assign` | — |
| POST | `admin/amial/zone/assign-from-kyc` | `App\Http\Controllers\Admin\AdminZoneController@assignFromKyc` | — |
| POST | `admin/amial/zones/update` | `App\Http\Controllers\Admin\ZoneManagementController@update` | — |
| POST | `admin/auth/change-pin` | `App\Http\Controllers\Admin\Auth\ChangeLoginPinController@update` | — |
| POST | `admin/auth/login` | `App\Http\Controllers\Admin\Auth\LoginController@submit` | — |
| POST | `admin/auth/two-factor` | `App\Http\Controllers\Admin\Auth\TwoFactorChallengeController@verify` | — |
| DELETE | `admin/banner/delete/{id}` | `App\Http\Controllers\Admin\BannerController@delete` | — |
| POST | `admin/banner/status/{id}` | `App\Http\Controllers\Admin\BannerController@status` | — |
| POST | `admin/banner/store` | `App\Http\Controllers\Admin\BannerController@store` | — |
| POST | `admin/banner/update/{id}` | `App\Http\Controllers\Admin\BannerController@update` | — |
| POST | `admin/blog/category/delete/{id}` | `App\Http\Controllers\Admin\BlogCategoryController@delete` | — |
| POST | `admin/blog/category/store` | `App\Http\Controllers\Admin\BlogCategoryController@store` | — |
| POST | `admin/blog/category/update/{id}` | `App\Http\Controllers\Admin\BlogCategoryController@update` | — |
| PUT | `admin/business-settings/charge-setup` | `App\Http\Controllers\Admin\BusinessSettingsController@chargeSetupUpdate` | — |
| POST | `admin/business-settings/disputes-reason-time-update` | `App\Http\Controllers\Admin\DisputeController@disputesReasonTimeUpdate` | — |
| POST | `admin/business-settings/language/add-new` | `App\Http\Controllers\Admin\LanguageController@store` | — |
| POST | `admin/business-settings/language/remove-key/{lang}` | `App\Http\Controllers\Admin\LanguageController@translateKeyRemove` | — |
| POST | `admin/business-settings/language/translate-submit/{lang}` | `App\Http\Controllers\Admin\LanguageController@translateSubmit` | — |
| POST | `admin/business-settings/language/update` | `App\Http\Controllers\Admin\LanguageController@update` | — |
| POST | `admin/business-settings/language/update-default-status` | `App\Http\Controllers\Admin\LanguageController@updateDefaultStatus` | — |
| POST | `admin/business-settings/language/update-status` | `App\Http\Controllers\Admin\LanguageController@updateStatus` | — |
| POST | `admin/business-settings/mail-config-status` | `App\Http\Controllers\Admin\BusinessSettingsController@mailConfigStatus` | — |
| POST | `admin/business-settings/mail-config-update` | `App\Http\Controllers\Admin\BusinessSettingsController@mailConfigUpdate` | — |
| POST | `admin/business-settings/otp-setup-update` | `App\Http\Controllers\Admin\BusinessSettingsController@otpSetupUpdate` | — |
| POST | `admin/business-settings/recaptcha-update` | `App\Http\Controllers\Admin\BusinessSettingsController@recaptchaUpdate` | — |
| POST | `admin/business-settings/report-disputes-status` | `App\Http\Controllers\Admin\DisputeController@disputesReasonSettingsStatus` | — |
| POST | `admin/business-settings/system-feature-update` | `App\Http\Controllers\Admin\BusinessSettingsController@systemFeatureUpdate` | — |
| POST | `admin/business-settings/test-fcm` | `App\Http\Controllers\Admin\BusinessSettingsController@testFcm` | — |
| POST | `admin/business-settings/transaction-limits/{transaction_type}` | `App\Http\Controllers\Admin\BusinessSettingsController@transactionLimitsUpdate` | — |
| POST | `admin/business-settings/update-business-setting-data` | `App\Http\Controllers\Admin\BusinessSettingsController@updateBusinessSettingData` | — |
| POST | `admin/business-settings/update-fcm` | `App\Http\Controllers\Admin\BusinessSettingsController@updateFcm` | — |
| POST | `admin/business-settings/update-fcm-messages` | `App\Http\Controllers\Admin\BusinessSettingsController@updateFcmMessages` | — |
| POST | `admin/business-settings/update-setup` | `App\Http\Controllers\Admin\BusinessSettingsController@businessSetup` | — |
| POST | `admin/disputes/change-status` | `App\Http\Controllers\Admin\DisputeController@changeStatus` | — |
| POST | `admin/faq/category/delete/{id}` | `App\Http\Controllers\Admin\FAQCategoryController@delete` | — |
| POST | `admin/faq/category/store` | `App\Http\Controllers\Admin\FAQCategoryController@store` | — |
| POST | `admin/faq/category/update/{id}` | `App\Http\Controllers\Admin\FAQCategoryController@update` | — |
| DELETE | `admin/faq/delete/{id}` | `App\Http\Controllers\Admin\FAQController@delete` | — |
| POST | `admin/faq/status/{id}/{status}` | `App\Http\Controllers\Admin\FAQController@status` | — |
| POST | `admin/faq/store` | `App\Http\Controllers\Admin\FAQController@store` | — |
| POST | `admin/faq/update-download` | `App\Http\Controllers\Admin\FAQController@updateDownload` | — |
| POST | `admin/faq/update/{id}` | `App\Http\Controllers\Admin\FAQController@update` | — |
| POST | `admin/maintenance/{key}/disable` | `App\Http\Controllers\Api\V1\Amial\MaintenanceController@disable` | — |
| POST | `admin/maintenance/{key}/enable` | `App\Http\Controllers\Api\V1\Amial\MaintenanceController@enable` | — |
| POST | `admin/merchant-config/merchant-payment-otp-verification-update` | `App\Http\Controllers\Admin\BusinessSettingsController@merchantPaymentOtpUpdate` | — |
| POST | `admin/merchant-config/settings-update` | `App\Http\Controllers\Admin\BusinessSettingsController@merchantSettingUpdate` | — |
| DELETE | `admin/notification/delete/{id}` | `App\Http\Controllers\Admin\NotificationController@delete` | — |
| POST | `admin/notification/status/{id}/{status}` | `App\Http\Controllers\Admin\NotificationController@status` | — |
| POST | `admin/notification/store` | `App\Http\Controllers\Admin\NotificationController@store` | — |
| POST | `admin/notification/update/{id}` | `App\Http\Controllers\Admin\NotificationController@update` | — |
| POST | `admin/settings` | `App\Http\Controllers\Admin\DashboardController@settingsUpdate` | — |
| POST | `admin/settings-password` | `App\Http\Controllers\Admin\DashboardController@settingsPasswordUpdate` | — |
| POST | `admin/support-center/approvals/{id}/approve` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@approveRequest` | — |
| POST | `admin/support-center/approvals/{id}/reject` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@rejectRequest` | — |
| POST | `admin/support-center/customers/{id}/freeze` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@freeze` | — |
| POST | `admin/support-center/customers/{id}/require-kyc` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@requireKyc` | — |
| POST | `admin/support-center/customers/{id}/reset-pin` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@resetPin` | — |
| POST | `admin/support-center/customers/{id}/revoke-sessions` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@revokeSessions` | — |
| POST | `admin/support-center/devices/{deviceRowId}/block` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@blockDevice` | — |
| POST | `admin/support-center/insider/alerts/{id}/ack` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@acknowledgeAlert` | — |
| POST | `admin/support-center/tickets` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@createTicket` | — |
| POST | `admin/support-center/tickets/{id}/note` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@addTicketNote` | — |
| POST | `admin/support-center/tickets/{id}/update` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@updateTicket` | — |
| POST | `admin/support-center/wrong-transfer/open` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@openWrongTransferClaim` | — |
| POST | `admin/support-center/wrong-transfer/{ulid}/reject` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@rejectWrongTransferClaim` | — |
| POST | `admin/support-center/wrong-transfer/{ulid}/resolve` | `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@resolveWrongTransferClaim` | — |

## إجراءات إدارية بلا صلاحية `platform:` ظاهرة

- `POST admin/amial/2fa/confirm` — `App\Http\Controllers\Admin\Admin2FAController@confirm`
- `POST admin/amial/2fa/disable` — `App\Http\Controllers\Admin\Admin2FAController@disable`
- `POST admin/amial/2fa/regenerate-recovery-codes` — `App\Http\Controllers\Admin\Admin2FAController@regenerateRecoveryCodes`
- `POST admin/amial/2fa/setup` — `App\Http\Controllers\Admin\Admin2FAController@setup`
- `POST admin/amial/agents/{userId}/approve` — `App\Http\Controllers\Admin\AdminAgentNetworkController@approve`
- `PUT admin/amial/agents/{userId}/limits` — `App\Http\Controllers\Admin\AdminAgentNetworkController@updateLimits`
- `POST admin/amial/agents/{userId}/suspend` — `App\Http\Controllers\Admin\AdminAgentNetworkController@suspend`
- `POST admin/amial/aml/alerts/{ulid}/resolve` — `App\Http\Controllers\Admin\AdminAmlController@resolveAlert`
- `POST admin/amial/aml/flagged/{ulid}/approve` — `App\Http\Controllers\Admin\AdminAmlController@approveFlagged`
- `POST admin/amial/aml/flagged/{ulid}/reject` — `App\Http\Controllers\Admin\AdminAmlController@rejectFlagged`
- `POST admin/amial/aml/investigations` — `App\Http\Controllers\Admin\AdminAmlController@openInvestigation`
- `POST admin/amial/aml/investigations/{id}/action` — `App\Http\Controllers\Admin\AdminAmlController@investigationAction`
- `POST admin/amial/aml/investigations/{id}/close` — `App\Http\Controllers\Admin\AdminAmlController@closeInvestigation`
- `POST admin/amial/aml/investigations/{id}/evidence` — `App\Http\Controllers\Admin\AdminAmlController@investigationEvidence`
- `POST admin/amial/aml/investigations/{id}/reopen` — `App\Http\Controllers\Admin\AdminAmlController@reopenInvestigation`
- `POST admin/amial/aml/investigations/{id}/str` — `App\Http\Controllers\Admin\AdminAmlController@generateStr`
- `POST admin/amial/aml/reports/ctr` — `App\Http\Controllers\Admin\AdminAmlController@generateCtr`
- `POST admin/amial/aml/reports/{id}/submit` — `App\Http\Controllers\Admin\AdminAmlController@submitReport`
- `PATCH admin/amial/aml/rules/{id}` — `App\Http\Controllers\Admin\AdminAmlController@updateRule`
- `POST admin/amial/aml/rules/{id}/toggle` — `App\Http\Controllers\Admin\AdminAmlController@toggleRule`
- `POST admin/amial/aml/sanctions/{id}/review` — `App\Http\Controllers\Admin\AdminAmlController@reviewSanction`
- `POST admin/amial/aml/users/{userId}/override` — `App\Http\Controllers\Admin\AdminAmlController@setUserOverride`
- `POST admin/amial/catalog` — `App\Http\Controllers\Admin\ProductCatalogCenterController@store`
- `POST admin/amial/catalog/images` — `App\Http\Controllers\Admin\ProductCatalogCenterController@uploadImage`
- `POST admin/amial/catalog/import` — `App\Http\Controllers\Admin\ProductCatalogCenterController@import`
- `POST admin/amial/catalog/{id}/review` — `App\Http\Controllers\Admin\ProductCatalogCenterController@review`
- `POST admin/amial/charity/campaigns/{ulid}/approve` — `App\Http\Controllers\Admin\AdminCharityController@approveCampaign`
- `POST admin/amial/charity/campaigns/{ulid}/archive` — `App\Http\Controllers\Admin\AdminCharityController@archiveCampaign`
- `POST admin/amial/charity/campaigns/{ulid}/cancel` — `App\Http\Controllers\Admin\AdminCharityController@cancelCampaign`
- `POST admin/amial/charity/campaigns/{ulid}/close` — `App\Http\Controllers\Admin\AdminCharityController@closeCampaign`
- `POST admin/amial/charity/campaigns/{ulid}/delete` — `App\Http\Controllers\Admin\AdminCharityController@deleteCampaign`
- `POST admin/amial/charity/campaigns/{ulid}/pause` — `App\Http\Controllers\Admin\AdminCharityController@pauseCampaign`
- `POST admin/amial/charity/campaigns/{ulid}/reject` — `App\Http\Controllers\Admin\AdminCharityController@rejectCampaign`
- `POST admin/amial/charity/campaigns/{ulid}/submit` — `App\Http\Controllers\Admin\AdminCharityController@submitCampaignDraft`
- `POST admin/amial/charity/donations/{ulid}/refund` — `App\Http\Controllers\Admin\AdminCharityController@refundDonation`
- `POST admin/amial/charity/organizations` — `App\Http\Controllers\Admin\AdminCharityController@createOrg`
- `POST admin/amial/charity/organizations/{orgUlid}/campaigns` — `App\Http\Controllers\Admin\AdminCharityController@createCampaign`
- `POST admin/amial/charity/organizations/{ulid}/reject` — `App\Http\Controllers\Admin\AdminCharityController@rejectOrg`
- `POST admin/amial/charity/organizations/{ulid}/suspend` — `App\Http\Controllers\Admin\AdminCharityController@suspendOrg`
- `POST admin/amial/charity/organizations/{ulid}/verify` — `App\Http\Controllers\Admin\AdminCharityController@verifyOrg`
- `POST admin/amial/charity/settlements/generate` — `App\Http\Controllers\Admin\AdminCharityController@generateSettlement`
- `POST admin/amial/charity/settlements/{ulid}/payout` — `App\Http\Controllers\Admin\AdminCharityController@payoutSettlement`
- `POST admin/amial/charity/settlements/{ulid}/transferred` — `App\Http\Controllers\Admin\AdminCharityController@markTransferred`
- `POST admin/amial/charity/uploads` — `App\Http\Controllers\Admin\AdminCharityController@uploadImage`
- `POST admin/amial/control-center/approvals/{id}` — `App\Http\Controllers\Admin\ControlCenterController@decide`
- `POST admin/amial/control-center/approvals/{id}/cancel` — `App\Http\Controllers\Admin\ControlCenterController@cancel`
- `POST admin/amial/control-center/features/{key}` — `App\Http\Controllers\Admin\ControlCenterController@change`
- `POST admin/amial/control-center/governance` — `App\Http\Controllers\Admin\ControlCenterController@changeGovernance`
- `POST admin/amial/customer/{id}/action` — `App\Http\Controllers\Admin\CustomerCenterController@act`
- `POST admin/amial/email-center/challenges/{challengeId}/revoke` — `App\Http\Controllers\Admin\EmailVerificationCenterController@revoke`
- `POST admin/amial/entitlements/matrix` — `App\Http\Controllers\Admin\EntitlementCenterController@setCell`
- `DELETE admin/amial/entitlements/matrix` — `App\Http\Controllers\Admin\EntitlementCenterController@resetCell`
- `POST admin/amial/entitlements/merchants/{id}/override` — `App\Http\Controllers\Admin\EntitlementCenterController@setOverride`
- `DELETE admin/amial/entitlements/merchants/{id}/override/{overrideId}` — `App\Http\Controllers\Admin\EntitlementCenterController@removeOverride`
- `POST admin/amial/evidence-requests/{kind}/{reference}` — `App\Http\Controllers\Admin\EvidenceRequestController@store`
- `POST admin/amial/fees` — `App\Http\Controllers\Admin\FeeSchemeController@webStore`
- `POST admin/amial/fees/profit/distribution` — `App\Http\Controllers\Admin\FeeSchemeController@requestProfitDistribution`
- `POST admin/amial/fees/profit/distribution/{id}/decide` — `App\Http\Controllers\Admin\FeeSchemeController@decideProfitDistribution`
- `POST admin/amial/fees/profit/payment-record` — `App\Http\Controllers\Admin\FeeSchemeController@recordProfitPayment`
- `POST admin/amial/fees/simulate` — `App\Http\Controllers\Admin\FeeSchemeController@simulate`
- `POST admin/amial/fees/{id}/deactivate` — `App\Http\Controllers\Admin\FeeSchemeController@webDeactivate`
- `POST admin/amial/fx/rates` — `App\Http\Controllers\Admin\FxRateController@save`
- `POST admin/amial/hub/agents/daily/unlock` — `App\Http\Controllers\Admin\AgentSupervisionController@dailyUnlock`
- `POST admin/amial/hub/agents/daily/{ulid}/accept` — `App\Http\Controllers\Admin\AgentSupervisionController@dailyAccept`
- `POST admin/amial/hub/agents/daily/{ulid}/reject` — `App\Http\Controllers\Admin\AgentSupervisionController@dailyReject`
- `POST admin/amial/hub/agents/{id}/credit` — `App\Http\Controllers\Admin\AdminHubController@agentCredit`
- `POST admin/amial/hub/finance/topup` — `App\Http\Controllers\Admin\AdminHubController@adminTopup`
- `POST admin/amial/hub/limits/tiers/{tier}` — `App\Http\Controllers\Admin\UserLimitCenterController@updateTierPolicy`
- `POST admin/amial/hub/limits/users/{userId}` — `App\Http\Controllers\Admin\UserLimitCenterController@update`
- `POST admin/amial/hub/plans` — `App\Http\Controllers\Admin\PlanCatalogController@store`
- `POST admin/amial/hub/plans/{plan}` — `App\Http\Controllers\Admin\PlanCatalogController@update`
- `POST admin/amial/hub/plans/{plan}/toggle` — `App\Http\Controllers\Admin\PlanCatalogController@toggle`
- `POST admin/amial/hub/settings/flag` — `App\Http\Controllers\Admin\AdminHubController@settingsToggle`
- `POST admin/amial/hub/settlements/{ulid}/approve` — `App\Http\Controllers\Admin\AdminHubController@settlementApprove`
- `POST admin/amial/hub/settlements/{ulid}/reject` — `App\Http\Controllers\Admin\AdminHubController@settlementReject`
- `POST admin/amial/hub/staff/{id}/toggle-active` — `App\Http\Controllers\Admin\AdminHubController@staffToggle`
- `POST admin/amial/hub/subscriptions/{merchantId}/extend` — `App\Http\Controllers\Admin\AdminHubController@subsExtend`
- `POST admin/amial/hub/subscriptions/{merchantId}/plan` — `App\Http\Controllers\Admin\AdminHubController@subsChangePlan`
- `POST admin/amial/hub/transfer` — `App\Http\Controllers\Admin\AdminHubController@transfer`
- `POST admin/amial/hub/users/{id}/documents` — `App\Http\Controllers\Admin\AdminHubController@uploadDocument`
- `POST admin/amial/hub/users/{id}/kyc` — `App\Http\Controllers\Admin\AdminHubController@kycStatus`
- `POST admin/amial/hub/users/{id}/profile` — `App\Http\Controllers\Admin\AdminHubController@updateProfile`
- `POST admin/amial/hub/users/{id}/toggle-active` — `App\Http\Controllers\Admin\AdminHubController@toggleActive`
- `POST admin/amial/hub/zones/operational-policy` — `App\Http\Controllers\Admin\ZoneControlController@updateOperationalPolicy`
- `POST admin/amial/hub/zones/users/{id}/reassign` — `App\Http\Controllers\Admin\ZoneControlController@reassign`
- `POST admin/amial/hub/{slug}/users` — `App\Http\Controllers\Api\V1\Auth\AccountOpeningBoundaryController@operator`
- `POST admin/amial/invoices/{id}/cancel` — `App\Http\Controllers\Admin\MerchantInvoiceCenterController@cancel`
- `POST admin/amial/kyc/center/accounts/{id}/agent-operating-profile` — `App\Http\Controllers\Admin\UnifiedVerificationCenterController@decideAgent`
- `POST admin/amial/kyc/center/accounts/{id}/ai` — `App\Http\Controllers\Admin\KycAiReviewController@run`
- `POST admin/amial/kyc/center/accounts/{id}/decision` — `App\Http\Controllers\Admin\UnifiedVerificationCenterController@decide`
- `POST admin/amial/kyc/center/accounts/{id}/merchant-verification` — `App\Http\Controllers\Admin\UnifiedVerificationCenterController@decideMerchant`
- `POST admin/amial/kyc/changes/open` — `App\Http\Controllers\Admin\ProfileChangeRequestController@open`
- `POST admin/amial/kyc/changes/{id}/decide` — `App\Http\Controllers\Admin\ProfileChangeRequestController@decide`
- `POST admin/amial/kyc/documents/{id}/approve` — `App\Http\Controllers\Api\V1\Amial\KycDocumentController@approve`
- `POST admin/amial/kyc/documents/{id}/fields` — `App\Http\Controllers\Api\V1\Amial\KycDocumentController@confirmFields`
- `POST admin/amial/kyc/documents/{id}/reject` — `App\Http\Controllers\Api\V1\Amial\KycDocumentController@reject`
- `POST admin/amial/kyc/documents/{id}/reread` — `App\Http\Controllers\Api\V1\Amial\KycDocumentController@reread`
- `POST admin/amial/kyc/residence/{verificationId}/decision` — `App\Http\Controllers\Admin\KycResidenceAdminController@decide`
- `POST admin/amial/kyc/restricted/users/{userId}/in-person-verify` — `App\Http\Controllers\Admin\KycRestrictedReviewController@verifyInPerson`
- `POST admin/amial/kyc/users/{id}/activate` — `App\Http\Controllers\Api\V1\Amial\KycDocumentController@activateAccount`
- `POST admin/amial/ledger/reconciliation/run` — `App\Http\Controllers\Admin\LedgerCenterController@runReconciliation`
- `POST admin/amial/legal` — `App\Http\Controllers\Admin\LegalTermsController@webStore`
- `POST admin/amial/locale` — `Closure`
- `POST admin/amial/merchant-center/{id}/access` — `App\Http\Controllers\Admin\MerchantCenterController@grantAccess`
- `DELETE admin/amial/merchant-center/{id}/access/{grantId}` — `App\Http\Controllers\Admin\MerchantCenterController@revokeAccess`
- `POST admin/amial/merchant-center/{id}/devices/{deviceId}/toggle` — `App\Http\Controllers\Admin\MerchantCenterController@toggleDevice`
- `POST admin/amial/merchant-center/{id}/freeze` — `App\Http\Controllers\Admin\MerchantCenterController@toggleFreeze`
- `POST admin/amial/merchant-center/{id}/note` — `App\Http\Controllers\Admin\MerchantCenterController@addNote`
- `POST admin/amial/merchant-center/{id}/plan` — `App\Http\Controllers\Admin\MerchantCenterController@changePlan`
- `POST admin/amial/merchant-center/{id}/revoke-sessions` — `App\Http\Controllers\Admin\MerchantCenterController@revokeSessions`
- `POST admin/amial/merchant-center/{id}/risk-tier` — `App\Http\Controllers\Admin\MerchantCenterController@setRiskTier`
- `POST admin/amial/merchant-center/{id}/staff/{posId}/disable` — `App\Http\Controllers\Admin\MerchantCenterController@disableStaff`
- `POST admin/amial/merchant-center/{id}/ticket` — `App\Http\Controllers\Admin\MerchantCenterController@openTicket`
- `POST admin/amial/merchant-payouts/{ulid}/approve` — `App\Http\Controllers\Admin\AdminMerchantPayoutController@approve`
- `POST admin/amial/merchant-payouts/{ulid}/mark-paid` — `App\Http\Controllers\Admin\AdminMerchantPayoutController@markPaid`
- `POST admin/amial/merchant-payouts/{ulid}/reject` — `App\Http\Controllers\Admin\AdminMerchantPayoutController@reject`
- `POST admin/amial/merchants/verification/{id}/approve` — `App\Http\Controllers\Admin\MerchantVerificationAdminController@approve`
- `POST admin/amial/merchants/verification/{id}/identity-lookup` — `App\Http\Controllers\Admin\MerchantVerificationAdminController@lookupIdentity`
- `POST admin/amial/merchants/verification/{id}/reject` — `App\Http\Controllers\Admin\MerchantVerificationAdminController@reject`
- `POST admin/amial/merchants/verification/{id}/resubmit` — `App\Http\Controllers\Admin\MerchantVerificationAdminController@requestResubmission`
- `PUT admin/amial/merchants/{userId}/tier` — `App\Http\Controllers\Admin\AdminMerchantRiskController@setTier`
- `POST admin/amial/merchants/{userId}/verify` — `App\Http\Controllers\Admin\AdminMerchantRiskController@verify`
- `POST admin/amial/operations/{area}/policy` — `App\Http\Controllers\Admin\OperationsDeskController@policy`
- `POST admin/amial/operations/{area}/records/{id}` — `App\Http\Controllers\Admin\OperationsDeskController@note`
- `POST admin/amial/ops/operators` — `App\Http\Controllers\Admin\OperatorRolesController@store`
- `POST admin/amial/ops/pdf-doctor` — `App\Http\Controllers\Admin\OpsConsoleController@pdfDoctor`
- `POST admin/amial/ops/retry` — `App\Http\Controllers\Admin\OpsConsoleController@retry`
- `POST admin/amial/ops/roles/{userId}` — `App\Http\Controllers\Admin\OperatorRolesController@update`
- `POST admin/amial/otp/close-door` — `App\Http\Controllers\Admin\OtpCenterController@closeDoor`
- `POST admin/amial/otp/numbers` — `App\Http\Controllers\Admin\OtpCenterController@store`
- `POST admin/amial/otp/numbers/{id}/toggle` — `App\Http\Controllers\Admin\OtpCenterController@toggle`
- `POST admin/amial/otp/policy` — `App\Http\Controllers\Admin\OtpCenterController@updatePolicy`
- `POST admin/amial/otp/providers/{channel}/{key}` — `App\Http\Controllers\Admin\OtpCenterController@updateProvider`
- `POST admin/amial/otp/test-send` — `App\Http\Controllers\Admin\OtpCenterController@testSend`
- `POST admin/amial/partner-settlements/{id}/approve` — `App\Http\Controllers\Api\V1\Amial\SettlementController@approve`
- `POST admin/amial/partner-settlements/{id}/cancel` — `App\Http\Controllers\Api\V1\Amial\SettlementController@cancel`
- `POST admin/amial/partner-settlements/{id}/complete` — `App\Http\Controllers\Api\V1\Amial\SettlementController@complete`
- `POST admin/amial/partner-settlements/{id}/process` — `App\Http\Controllers\Api\V1\Amial\SettlementController@process`
- `POST admin/amial/partner-settlements/{id}/reject` — `App\Http\Controllers\Api\V1\Amial\SettlementController@reject`
- `POST admin/amial/partner-settlements/{id}/submit` — `App\Http\Controllers\Api\V1\Amial\SettlementController@submit`
- `POST admin/amial/recovery-evidence/{kind}/{reference}` — `App\Http\Controllers\Admin\EvidenceRequestController@store`
- `POST admin/amial/recovery/{ulid}/approve` — `App\Http\Controllers\Admin\AccountRecoveryController@webApprove`
- `POST admin/amial/recovery/{ulid}/reject` — `App\Http\Controllers\Admin\AccountRecoveryController@webReject`
- `POST admin/amial/registration-dossiers` — `App\Http\Controllers\Admin\RegistrationDossierController@store`
- `POST admin/amial/reporting-center/digest` — `App\Http\Controllers\Admin\ReportOperationsController@digest`
- `POST admin/amial/reporting-center/liquidity-watch` — `App\Http\Controllers\Admin\ReportOperationsController@watch`
- `POST admin/amial/reporting-center/match-now` — `App\Http\Controllers\Admin\ReportOperationsController@matchNow`
- `POST admin/amial/reporting-center/reviews` — `App\Http\Controllers\Admin\ReportOperationsController@review`
- `POST admin/amial/review-queue/{area}` — `App\Http\Controllers\Admin\ReviewQueueController@save`
- `POST admin/amial/review-queue/{area}/{id}/decision` — `App\Http\Controllers\Admin\ReviewQueueController@decide`
- `POST admin/amial/runtime-settings` — `App\Http\Controllers\Admin\RuntimeSettingsController@update`
- `POST admin/amial/runtime-settings/test-alert` — `App\Http\Controllers\Admin\RuntimeSettingsController@testAlert`
- `POST admin/amial/safe-payments/{ulid}/partial` — `App\Http\Controllers\Admin\AdminSafePaymentController@resolvePartial`
- `POST admin/amial/safe-payments/{ulid}/partial-preview` — `App\Http\Controllers\Admin\AdminSafePaymentController@previewPartial`
- `POST admin/amial/safe-payments/{ulid}/refund` — `App\Http\Controllers\Admin\AdminSafePaymentController@resolveRefund`
- `POST admin/amial/safe-payments/{ulid}/release` — `App\Http\Controllers\Admin\AdminSafePaymentController@resolveRelease`
- `POST admin/amial/saher/findings/{id}/quarantine` — `App\Http\Controllers\Admin\SaherAutoFixController@quarantine`
- `POST admin/amial/saher/findings/{id}/quarantine/unblock` — `App\Http\Controllers\Admin\SaherAutoFixController@release`
- `POST admin/amial/saher/findings/{id}/remediation` — `App\Http\Controllers\Admin\SaherRemediationController@open`
- `POST admin/amial/saher/findings/{id}/rule` — `App\Http\Controllers\Admin\SaherController@rule`
- `POST admin/amial/saher/scan` — `App\Http\Controllers\Admin\SaherController@scan`
- `POST admin/amial/sentinel/block` — `App\Http\Controllers\Admin\SentinelDashboardController@block`
- `POST admin/amial/sentinel/policy` — `App\Http\Controllers\Admin\SentinelDashboardController@updatePolicy`
- `POST admin/amial/sentinel/unblock` — `App\Http\Controllers\Admin\SentinelDashboardController@unblock`
- `POST admin/amial/sentinel/whitelist` — `App\Http\Controllers\Admin\SentinelDashboardController@whitelistIp`
- `POST admin/amial/settlements/handovers/{ulid}/confirm` — `App\Http\Controllers\Admin\AdminAgentNetworkController@confirmHandover`
- `POST admin/amial/settlements/handovers/{ulid}/dispute` — `App\Http\Controllers\Admin\AdminAgentNetworkController@disputeHandover`
- `POST admin/amial/settlements/{ulid}/approve` — `App\Http\Controllers\Admin\AdminAgentNetworkController@approveSettlement`
- `POST admin/amial/surface/bill-providers/{id}/configure` — `App\Http\Controllers\Admin\AdminSurfaceController@configureBillProvider`
- `POST admin/amial/surface/bill-providers/{id}/refresh` — `App\Http\Controllers\Admin\AdminSurfaceController@refreshBillProvider`
- `POST admin/amial/surface/bill-providers/{id}/services/{serviceId?}` — `App\Http\Controllers\Admin\AdminSurfaceController@saveBillServiceRouting`
- `POST admin/amial/surface/bill-providers/{id}/toggle` — `App\Http\Controllers\Admin\AdminSurfaceController@toggleBillProvider`
- `POST admin/amial/surface/funds/{id}/status` — `App\Http\Controllers\Admin\AdminSurfaceController@updateFundStatus`
- `POST admin/amial/surface/payment-requests/{id}/cancel` — `App\Http\Controllers\Admin\AdminSurfaceController@cancelPaymentRequest`
- `POST admin/amial/system/errors/{id}` — `App\Http\Controllers\Admin\SystemHealthController@updateError`
- `POST admin/amial/system/errors/{id}/retry-backup` — `App\Http\Controllers\Admin\SystemHealthController@retryBackup`
- `POST admin/amial/system/health/run-check` — `App\Http\Controllers\Admin\SystemHealthController@runCheck`
- `POST admin/amial/system/muwathaq/dispatch-pending` — `App\Http\Controllers\Admin\SystemHealthController@dispatchMuwathaq`
- `POST admin/amial/vault/exports` — `App\Http\Controllers\Admin\AdminVaultController@requestExport`
- `POST admin/amial/vault/integrity-run` — `App\Http\Controllers\Admin\AdminVaultController@runIntegrity`
- `POST admin/amial/vault/legal-holds` — `App\Http\Controllers\Admin\AdminVaultController@requestLegalHold`
- `POST admin/amial/vault/legal-holds/{id}/release` — `App\Http\Controllers\Admin\AdminVaultController@requestReleaseLegalHold`
- `POST admin/amial/verticals` — `App\Http\Controllers\Admin\VerticalCenterController@store`
- `POST admin/amial/verticals/{code}` — `App\Http\Controllers\Admin\VerticalCenterController@update`
- `DELETE admin/amial/verticals/{code}` — `App\Http\Controllers\Admin\VerticalCenterController@destroy`
- `POST admin/amial/verticals/{code}/toggle` — `App\Http\Controllers\Admin\VerticalCenterController@toggle`
- `POST admin/amial/whatsapp/limits` — `App\Http\Controllers\Admin\WhatsappLimitController@save`
- `POST admin/amial/zone/assign` — `App\Http\Controllers\Admin\AdminZoneController@assign`
- `POST admin/amial/zone/assign-from-kyc` — `App\Http\Controllers\Admin\AdminZoneController@assignFromKyc`
- `POST admin/amial/zones/update` — `App\Http\Controllers\Admin\ZoneManagementController@update`
- `POST admin/auth/change-pin` — `App\Http\Controllers\Admin\Auth\ChangeLoginPinController@update`
- `POST admin/auth/login` — `App\Http\Controllers\Admin\Auth\LoginController@submit`
- `POST admin/auth/two-factor` — `App\Http\Controllers\Admin\Auth\TwoFactorChallengeController@verify`
- `DELETE admin/banner/delete/{id}` — `App\Http\Controllers\Admin\BannerController@delete`
- `POST admin/banner/status/{id}` — `App\Http\Controllers\Admin\BannerController@status`
- `POST admin/banner/store` — `App\Http\Controllers\Admin\BannerController@store`
- `POST admin/banner/update/{id}` — `App\Http\Controllers\Admin\BannerController@update`
- `POST admin/blog/category/delete/{id}` — `App\Http\Controllers\Admin\BlogCategoryController@delete`
- `POST admin/blog/category/store` — `App\Http\Controllers\Admin\BlogCategoryController@store`
- `POST admin/blog/category/update/{id}` — `App\Http\Controllers\Admin\BlogCategoryController@update`
- `PUT admin/business-settings/charge-setup` — `App\Http\Controllers\Admin\BusinessSettingsController@chargeSetupUpdate`
- `POST admin/business-settings/disputes-reason-time-update` — `App\Http\Controllers\Admin\DisputeController@disputesReasonTimeUpdate`
- `POST admin/business-settings/language/add-new` — `App\Http\Controllers\Admin\LanguageController@store`
- `POST admin/business-settings/language/remove-key/{lang}` — `App\Http\Controllers\Admin\LanguageController@translateKeyRemove`
- `POST admin/business-settings/language/translate-submit/{lang}` — `App\Http\Controllers\Admin\LanguageController@translateSubmit`
- `POST admin/business-settings/language/update` — `App\Http\Controllers\Admin\LanguageController@update`
- `POST admin/business-settings/language/update-default-status` — `App\Http\Controllers\Admin\LanguageController@updateDefaultStatus`
- `POST admin/business-settings/language/update-status` — `App\Http\Controllers\Admin\LanguageController@updateStatus`
- `POST admin/business-settings/mail-config-status` — `App\Http\Controllers\Admin\BusinessSettingsController@mailConfigStatus`
- `POST admin/business-settings/mail-config-update` — `App\Http\Controllers\Admin\BusinessSettingsController@mailConfigUpdate`
- `POST admin/business-settings/otp-setup-update` — `App\Http\Controllers\Admin\BusinessSettingsController@otpSetupUpdate`
- `POST admin/business-settings/recaptcha-update` — `App\Http\Controllers\Admin\BusinessSettingsController@recaptchaUpdate`
- `POST admin/business-settings/report-disputes-status` — `App\Http\Controllers\Admin\DisputeController@disputesReasonSettingsStatus`
- `POST admin/business-settings/system-feature-update` — `App\Http\Controllers\Admin\BusinessSettingsController@systemFeatureUpdate`
- `POST admin/business-settings/test-fcm` — `App\Http\Controllers\Admin\BusinessSettingsController@testFcm`
- `POST admin/business-settings/transaction-limits/{transaction_type}` — `App\Http\Controllers\Admin\BusinessSettingsController@transactionLimitsUpdate`
- `POST admin/business-settings/update-business-setting-data` — `App\Http\Controllers\Admin\BusinessSettingsController@updateBusinessSettingData`
- `POST admin/business-settings/update-fcm` — `App\Http\Controllers\Admin\BusinessSettingsController@updateFcm`
- `POST admin/business-settings/update-fcm-messages` — `App\Http\Controllers\Admin\BusinessSettingsController@updateFcmMessages`
- `POST admin/business-settings/update-setup` — `App\Http\Controllers\Admin\BusinessSettingsController@businessSetup`
- `POST admin/disputes/change-status` — `App\Http\Controllers\Admin\DisputeController@changeStatus`
- `POST admin/emoney/store` — `App\Http\Controllers\Admin\EMoneyController@store`
- `POST admin/faq/category/delete/{id}` — `App\Http\Controllers\Admin\FAQCategoryController@delete`
- `POST admin/faq/category/store` — `App\Http\Controllers\Admin\FAQCategoryController@store`
- `POST admin/faq/category/update/{id}` — `App\Http\Controllers\Admin\FAQCategoryController@update`
- `DELETE admin/faq/delete/{id}` — `App\Http\Controllers\Admin\FAQController@delete`
- `POST admin/faq/status/{id}/{status}` — `App\Http\Controllers\Admin\FAQController@status`
- `POST admin/faq/store` — `App\Http\Controllers\Admin\FAQController@store`
- `POST admin/faq/update-download` — `App\Http\Controllers\Admin\FAQController@updateDownload`
- `POST admin/faq/update/{id}` — `App\Http\Controllers\Admin\FAQController@update`
- `POST admin/maintenance/{key}/disable` — `App\Http\Controllers\Api\V1\Amial\MaintenanceController@disable`
- `POST admin/maintenance/{key}/enable` — `App\Http\Controllers\Api\V1\Amial\MaintenanceController@enable`
- `POST admin/merchant-config/merchant-payment-otp-verification-update` — `App\Http\Controllers\Admin\BusinessSettingsController@merchantPaymentOtpUpdate`
- `POST admin/merchant-config/settings-update` — `App\Http\Controllers\Admin\BusinessSettingsController@merchantSettingUpdate`
- `DELETE admin/notification/delete/{id}` — `App\Http\Controllers\Admin\NotificationController@delete`
- `POST admin/notification/status/{id}/{status}` — `App\Http\Controllers\Admin\NotificationController@status`
- `POST admin/notification/store` — `App\Http\Controllers\Admin\NotificationController@store`
- `POST admin/notification/update/{id}` — `App\Http\Controllers\Admin\NotificationController@update`
- `POST admin/settings` — `App\Http\Controllers\Admin\DashboardController@settingsUpdate`
- `POST admin/settings-password` — `App\Http\Controllers\Admin\DashboardController@settingsPasswordUpdate`
- `POST admin/support-center/approvals/{id}/approve` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@approveRequest`
- `POST admin/support-center/approvals/{id}/reject` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@rejectRequest`
- `POST admin/support-center/customers/{id}/freeze` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@freeze`
- `POST admin/support-center/customers/{id}/require-kyc` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@requireKyc`
- `POST admin/support-center/customers/{id}/reset-pin` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@resetPin`
- `POST admin/support-center/customers/{id}/revoke-sessions` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@revokeSessions`
- `POST admin/support-center/devices/{deviceRowId}/block` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@blockDevice`
- `POST admin/support-center/devices/{deviceRowId}/unblock` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@unblockDevice`
- `POST admin/support-center/insider/alerts/{id}/ack` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@acknowledgeAlert`
- `POST admin/support-center/tickets` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@createTicket`
- `POST admin/support-center/tickets/{id}/note` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@addTicketNote`
- `POST admin/support-center/tickets/{id}/update` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@updateTicket`
- `POST admin/support-center/wrong-transfer/open` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@openWrongTransferClaim`
- `POST admin/support-center/wrong-transfer/{ulid}/reject` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@rejectWrongTransferClaim`
- `POST admin/support-center/wrong-transfer/{ulid}/resolve` — `App\Http\Controllers\Api\V1\Amial\SupportConsoleController@resolveWrongTransferClaim`
- `POST admin/withdraw/status-update` — `App\Http\Controllers\Admin\WithdrawController@status_update`
