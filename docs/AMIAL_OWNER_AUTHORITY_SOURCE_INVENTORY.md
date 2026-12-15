# Owner authority source inventory

Pinned preparation: `d19a6adea3d10b7700a39ea4324e6ae85d7485d7`.

Search candidates (default-branch index plus new pinned-tree owner files): **239**. Application 77; views 30; routes 3; tests 117; migrations 7; other 5. Strong direct-control candidates: 43. This is a candidate inventory, not proof of complete runtime coverage; search is capped at 100 results per query and may omit files. Frozen merchant files are listed for isolation only. Do not mass-edit permission checks or bypass financial/legal invariants.

## Direct-control candidates

- `01_backend/app/Console/Commands/AmialLedgerBackfill.php`
- `01_backend/app/Console/Commands/ManageZoneCommand.php`
- `01_backend/app/Http/Controllers/Admin/AdminCharityController.php`
- `01_backend/app/Http/Controllers/Admin/AdminSafePaymentController.php`
- `01_backend/app/Http/Controllers/Admin/ControlCenterController.php`
- `01_backend/app/Http/Controllers/Admin/DashboardController.php`
- `01_backend/app/Http/Controllers/Admin/FeeSchemeController.php`
- `01_backend/app/Http/Controllers/Admin/KycResidenceAdminController.php`
- `01_backend/app/Http/Controllers/Admin/OperatorRolesController.php`
- `01_backend/app/Http/Controllers/Admin/ProfileChangeRequestController.php`
- `01_backend/app/Http/Controllers/Admin/ReviewQueueController.php`
- `01_backend/app/Http/Controllers/Admin/UnifiedVerificationCenterController.php`
- `01_backend/app/Http/Controllers/Api/V1/Amial/SupportConsoleController.php`
- `01_backend/app/Models/ApprovalRequest.php`
- `01_backend/app/Models/ReconciliationCase.php`
- `01_backend/app/Models/User.php`
- `01_backend/app/Services/Admin/OperatorWorkspaceService.php`
- `01_backend/app/Services/AgentDailySettlementService.php`
- `01_backend/app/Services/AmlInvestigationService.php`
- `01_backend/app/Services/AmlRegulatoryReportService.php`
- `01_backend/app/Services/ApprovalService.php`
- `01_backend/app/Services/CharityService.php`
- `01_backend/app/Services/ControlCenterService.php`
- `01_backend/app/Services/CustomerCenterTargetPolicy.php`
- `01_backend/app/Services/FourEyesService.php`
- `01_backend/app/Services/Kyc/ProfileChangeRequestService.php`
- `01_backend/app/Services/Kyc/ResidenceVerificationService.php`
- `01_backend/app/Services/KycDocumentService.php`
- `01_backend/app/Services/LedgerService.php`
- `01_backend/app/Services/MerchantVerificationService.php`
- `01_backend/app/Services/OperationControl.php`
- `01_backend/app/Services/OwnerActionPolicy.php`
- `01_backend/app/Services/OwnerDirectiveService.php`
- `01_backend/app/Services/OwnerGovernanceService.php`
- `01_backend/app/Services/PlatformProfitDistributionService.php`
- `01_backend/app/Services/PlatformTabAccessService.php`
- `01_backend/app/Services/PlatformTreasuryService.php`
- `01_backend/app/Services/Reporting/TransactionMonitoringReportService.php`
- `01_backend/app/Services/SafePaymentService.php`
- `01_backend/app/Services/UniversalSettlementService.php`
- `01_backend/app/Services/Vault/VaultLegalHoldService.php`
- `01_backend/app/Services/Verification/AccountVerificationDecisionService.php`
- `01_backend/app/Support/PlatformAccessTabs.php`

## All indexed candidates and matched terms

| File | Matched terms |
|---|---|
| `01_backend/app/Console/Commands/AmialLedgerBackfill.php` | maker_admin_id |
| `01_backend/app/Console/Commands/EnsureDemoStaff.php` | PlatformRoleService |
| `01_backend/app/Console/Commands/ManageZoneCommand.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/app/Http/Controllers/Admin/AccountDossierPrintController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/AdminCharityController.php` | owner_code |
| `01_backend/app/Http/Controllers/Admin/AdminSafePaymentController.php` | FourEyesService, hasPlatformPermission, FOUR_EYES_VIOLATION |
| `01_backend/app/Http/Controllers/Admin/AdminSurfaceController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/AdminVaultController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/ControlCenterController.php` | hasPlatformPermission, owner_code, platform.control.approve |
| `01_backend/app/Http/Controllers/Admin/CustomerCenterController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/DashboardController.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/app/Http/Controllers/Admin/EmailVerificationCenterController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/FeeSchemeController.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/app/Http/Controllers/Admin/KycPrivacyAdminController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/KycResidenceAdminController.php` | hasPlatformPermission, FOUR_EYES_VIOLATION |
| `01_backend/app/Http/Controllers/Admin/MerchantCenterController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/OperationsDeskController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/OperatorRolesController.php` | isPlatformOwner, hasPlatformPermission, PlatformRoleService, PlatformAccessTabs |
| `01_backend/app/Http/Controllers/Admin/OperatorWorkspaceController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/OpsConsoleController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/ProfileChangeRequestController.php` | hasPlatformPermission, FOUR_EYES_VIOLATION |
| `01_backend/app/Http/Controllers/Admin/RegistrationDossierController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/ReportingCenterController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/ReportOperationsController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/ReviewQueueController.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/app/Http/Controllers/Admin/RuntimeSettingsController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/SaherController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/UnifiedVerificationCenterController.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/app/Http/Controllers/Admin/UserLimitCenterController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Admin/ZoneControlController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Api/V1/Amial/KycDocumentController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Api/V1/Amial/MaintenanceController.php` | hasPlatformPermission |
| `01_backend/app/Http/Controllers/Api/V1/Amial/SupportConsoleController.php` | isPlatformOwner, hasPlatformPermission, SELF_APPROVAL_FORBIDDEN, FOUR_EYES_VIOLATION, owner_code, platform.approvals.decide |
| `01_backend/app/Http/Middleware/PlatformPermissionMiddleware.php` | hasPlatformPermission |
| `01_backend/app/Models/ApprovalRequest.php` | maker_admin_id |
| `01_backend/app/Models/ReconciliationCase.php` | maker_admin_id |
| `01_backend/app/Models/User.php` | isPlatformOwner, hasPlatformPermission, PlatformAccessTabs |
| `01_backend/app/Services/Admin/AccountDossierPrintService.php` | hasPlatformPermission |
| `01_backend/app/Services/Admin/KycEvidenceService.php` | hasPlatformPermission |
| `01_backend/app/Services/Admin/OperatorWorkspaceService.php` | platform.approvals.decide |
| `01_backend/app/Services/AdminCenter/MerchantCenterService.php` | hasPlatformPermission |
| `01_backend/app/Services/AgentDailySettlementService.php` | FourEyesService, hasPlatformPermission |
| `01_backend/app/Services/AmlInvestigationService.php` | hasPlatformPermission, FOUR_EYES_VIOLATION |
| `01_backend/app/Services/AmlRegulatoryReportService.php` | FOUR_EYES_VIOLATION |
| `01_backend/app/Services/ApprovalService.php` | OwnerDirectiveService, maker_admin_id, SELF_APPROVAL_FORBIDDEN, platform.approvals.decide |
| `01_backend/app/Services/CharityService.php` | OwnerDirectiveService, platform.approvals.decide |
| `01_backend/app/Services/ControlCenterService.php` | isPlatformOwner, hasPlatformPermission, SELF_APPROVAL_FORBIDDEN, owner_code, platform.control.approve |
| `01_backend/app/Services/CustomerActionService.php` | hasPlatformPermission |
| `01_backend/app/Services/CustomerCenterService.php` | hasPlatformPermission |
| `01_backend/app/Services/CustomerCenterTargetPolicy.php` | FOUR_EYES_VIOLATION |
| `01_backend/app/Services/FourEyesService.php` | FourEyesService, FOUR_EYES_VIOLATION |
| `01_backend/app/Services/Kyc/GuardedKycDocumentService.php` | hasPlatformPermission |
| `01_backend/app/Services/Kyc/KycAiReviewService.php` | hasPlatformPermission |
| `01_backend/app/Services/Kyc/KycPrivacyService.php` | hasPlatformPermission |
| `01_backend/app/Services/Kyc/ProfileChangeRequestService.php` | hasPlatformPermission, FOUR_EYES_VIOLATION |
| `01_backend/app/Services/Kyc/ResidenceVerificationService.php` | FOUR_EYES_VIOLATION |
| `01_backend/app/Services/KycDocumentService.php` | FOUR_EYES_VIOLATION |
| `01_backend/app/Services/LedgerService.php` | maker_admin_id |
| `01_backend/app/Services/MerchantVerificationService.php` | FOUR_EYES_VIOLATION |
| `01_backend/app/Services/OperationControl.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/app/Services/OwnerActionPolicy.php` | pinned-tree |
| `01_backend/app/Services/OwnerDirectiveService.php` | isPlatformOwner, hasPlatformPermission, OwnerDirectiveService, owner_code |
| `01_backend/app/Services/OwnerGovernanceService.php` | pinned-tree |
| `01_backend/app/Services/PlatformLoginPinService.php` | PlatformRoleService |
| `01_backend/app/Services/PlatformProfitDistributionService.php` | hasPlatformPermission, maker_admin_id, platform.approvals.decide |
| `01_backend/app/Services/PlatformRoleService.php` | PlatformRoleService |
| `01_backend/app/Services/PlatformTabAccessService.php` | isPlatformOwner, hasPlatformPermission, PlatformAccessTabs |
| `01_backend/app/Services/PlatformTreasuryService.php` | maker_admin_id |
| `01_backend/app/Services/RegistrationDossierPdfService.php` | hasPlatformPermission |
| `01_backend/app/Services/Reporting/ReportDigestService.php` | hasPlatformPermission |
| `01_backend/app/Services/Reporting/TransactionMonitoringReportService.php` | maker_admin_id |
| `01_backend/app/Services/SafePaymentService.php` | FourEyesService |
| `01_backend/app/Services/UniversalSettlementService.php` | FourEyesService |
| `01_backend/app/Services/Vault/VaultArchiveSearchService.php` | hasPlatformPermission |
| `01_backend/app/Services/Vault/VaultLegalHoldService.php` | maker_admin_id, SELF_APPROVAL_FORBIDDEN |
| `01_backend/app/Services/Verification/AccountVerificationDecisionService.php` | FOUR_EYES_VIOLATION |
| `01_backend/app/Support/PlatformAccessTabs.php` | PlatformAccessTabs, platform.approvals.decide, platform.control.approve |
| `01_backend/database/migrations/2026_07_05_120000_create_insider_defense_tables.php` | maker_admin_id |
| `01_backend/database/migrations/2026_07_27_120000_amial_platform_operator_roles.php` | platform.approvals.decide |
| `01_backend/database/migrations/2026_08_03_100000_amial_teller_workspace.php` | maker_admin_id |
| `01_backend/database/migrations/2026_08_10_160000_amial_operator_rbac_five_roles.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/database/migrations/2026_08_20_120000_amial_reconciliation_cases.php` | maker_admin_id |
| `01_backend/database/migrations/2026_11_22_200000_control_center_governance.php` | platform.control.approve |
| `01_backend/database/migrations/2026_12_14_120000_seed_owner_governance_mode.php` | pinned-tree |
| `01_backend/docs/AMIAL_REVIEW_DECISIONS.md` | platform.approvals.decide |
| `01_backend/docs/CODEX_CLAUDE_HANDOFF_ROUND_1.md` | platform.approvals.decide |
| `01_backend/docs/CODEX_CLAUDE_HANDOFF_ROUND_2.md` | platform.approvals.decide |
| `01_backend/docs/PLATFORM_OWNER_AUTHORITY.md` | FourEyesService, isPlatformOwner, OwnerDirectiveService, PlatformAccessTabs |
| `01_backend/resources/views/admin-views/amial/charity/index.blade.php` | hasPlatformPermission, owner_code, platform.approvals.decide |
| `01_backend/resources/views/admin-views/amial/control-center/partials/quick.blade.php` | owner_code |
| `01_backend/resources/views/admin-views/amial/control-center/shell.blade.php` | hasPlatformPermission, owner_code |
| `01_backend/resources/views/admin-views/amial/customer/index.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/email-center/index.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/evidence-request.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/fees/profit.blade.php` | maker_admin_id |
| `01_backend/resources/views/admin-views/amial/hub/zones.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/kyc/index.blade.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/resources/views/admin-views/amial/ledger/index.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/operations-desk.blade.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/resources/views/admin-views/amial/operations-file.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/operations-link.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/operations-policy.blade.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/resources/views/admin-views/amial/partials/_sidebar.blade.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/resources/views/admin-views/amial/recovery/show.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/reporting-center/controls.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/reporting-center/operations.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/review-queue.blade.php` | pinned-tree |
| `01_backend/resources/views/admin-views/amial/review-start.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/saher/index.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/saher/show.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/security_events/index.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/surface/funds.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/surface/payment-requests.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/system/health.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/amial/vault/index.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/dashboard.blade.php` | hasPlatformPermission |
| `01_backend/resources/views/admin-views/support/console.blade.php` | maker_admin_id, owner_code |
| `01_backend/resources/views/layouts/admin/app.blade.php` | hasPlatformPermission |
| `01_backend/routes/admin.php` | platform.approvals.decide |
| `01_backend/routes/admin/amial.php` | platform.approvals.decide, platform.control.approve |
| `01_backend/routes/api/amial.php` | platform.approvals.decide |
| `01_backend/scripts/sweep-admin.php` | PlatformRoleService |
| `01_backend/tests/BankGrade/BankGradeAntiTheftSuiteTest.php` | maker_admin_id |
| `01_backend/tests/Feature/AccountOpeningBoundaryTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AccountRecoveryTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminCommandCenterGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminCompliancePanelsTest.php` | FOUR_EYES_VIOLATION |
| `01_backend/tests/Feature/AdminCreatedAccountReviewTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminCriticalRouteContractTest.php` | platform.approvals.decide |
| `01_backend/tests/Feature/AdminCsrfHardeningTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminDashboardTruthTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminDashboardWidgetsTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminDoorsAreGuardedTest.php` | hasPlatformPermission, PlatformRoleService |
| `01_backend/tests/Feature/AdminHubExtraPanelsTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminHubTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminLocaleAndDialogGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminMuwathaqOriginReadinessTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminNoRememberAndIdleTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminRoleHealingTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminTransactionIndexTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminTwoFactorDoorGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AdminUnblocksAnAccountGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AgentAlertTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AgentCommissionAndReportTest.php` | maker_admin_id |
| `01_backend/tests/Feature/AgentControlsAndGovernanceFixTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AgentDailySettlementTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AgentFundingHierarchyTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AgentGap018WithdrawalGovernanceTest.php` | FOUR_EYES_VIOLATION, PlatformRoleService |
| `01_backend/tests/Feature/AgentIdempotencyAndKillSwitchFixTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AgentNetworkApiTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AgentNetworkDoorGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/AgentPortalTest.php` | maker_admin_id |
| `01_backend/tests/Feature/AmialControlCenterTest.php` | SELF_APPROVAL_FORBIDDEN, PlatformRoleService, platform.control.approve |
| `01_backend/tests/Feature/AmialVaultAdminCenterTest.php` | hasPlatformPermission, PlatformRoleService |
| `01_backend/tests/Feature/AmlInvestigationCenterTest.php` | FOUR_EYES_VIOLATION |
| `01_backend/tests/Feature/AuditScreenArabicAndFiltersTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/CashHandoverTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/CharityPayoutAndFundTraceGuardTest.php` | PlatformRoleService, owner_code |
| `01_backend/tests/Feature/CustomerCenterTest.php` | hasPlatformPermission, FOUR_EYES_VIOLATION |
| `01_backend/tests/Feature/CustomerLegalNameLifecycleTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/CustomerProfileChangeApiTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/DonationsRegressionTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/EmailVerificationCenterGuardTest.php` | hasPlatformPermission, PlatformRoleService, PlatformAccessTabs |
| `01_backend/tests/Feature/ExternalAdjustmentControlTest.php` | maker_admin_id |
| `01_backend/tests/Feature/FamilyFundRegressionTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/FcmSettingsTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/FeatureFlagMaintenanceTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ForcePlatformPinChangeTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/FourEyesRuleTest.php` | FourEyesService, FOUR_EYES_VIOLATION, PlatformRoleService |
| `01_backend/tests/Feature/FourFeaturesConcurrencyTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/IdentityExpiryAndChangeRequestTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/InsiderDefenseTest.php` | SELF_APPROVAL_FORBIDDEN, owner_code |
| `01_backend/tests/Feature/KycDocumentTest.php` | FOUR_EYES_VIOLATION |
| `01_backend/tests/Feature/KycForensicWatermarkTest.php` | PlatformAccessTabs |
| `01_backend/tests/Feature/KycSequentialTierGuardTest.php` | platform.approvals.decide |
| `01_backend/tests/Feature/LedgerWalletReconciliationTest.php` | maker_admin_id |
| `01_backend/tests/Feature/MaintenanceWebTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/MerchantAccountIsUsableGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/MerchantCenterRoleMatrixTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/MerchantCentresAndCatalogImageGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/MerchantInvoiceFlowTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/MerchantVerificationTest.php` | FOUR_EYES_VIOLATION |
| `01_backend/tests/Feature/MerchantWithoutProfileGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/MoneyKeySplitTest.php` | hasPlatformPermission, PlatformRoleService |
| `01_backend/tests/Feature/MuwathaqRegistryPageTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/OperationalControlPlaneV2Test.php` | SELF_APPROVAL_FORBIDDEN, PlatformRoleService, owner_code |
| `01_backend/tests/Feature/OperationsDeskTest.php` | hasPlatformPermission, PlatformRoleService |
| `01_backend/tests/Feature/OperatorRolesAssignmentTest.php` | hasPlatformPermission |
| `01_backend/tests/Feature/OperatorSinglePermissionGrantGuardTest.php` | hasPlatformPermission, PlatformAccessTabs, platform.approvals.decide |
| `01_backend/tests/Feature/OperatorWorkspaceGuardTest.php` | maker_admin_id |
| `01_backend/tests/Feature/OtpCenterScreenTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/OwnerActionProofTest.php` | pinned-tree |
| `01_backend/tests/Feature/PaymentRequestRegressionTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/PlanCatalogTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/PlatformAdminLoginPinGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/PlatformOperatorRolesTest.php` | hasPlatformPermission, platform.approvals.decide |
| `01_backend/tests/Feature/PlatformPermissionCatalogGuardTest.php` | PlatformAccessTabs |
| `01_backend/tests/Feature/PlatformPermissionPrincipalIsolationTest.php` | hasPlatformPermission |
| `01_backend/tests/Feature/PlatformProfitDistributionTest.php` | SELF_APPROVAL_FORBIDDEN, PlatformRoleService |
| `01_backend/tests/Feature/PlatformRoleEnforcementTest.php` | isPlatformOwner, hasPlatformPermission, PlatformRoleService, PlatformAccessTabs, platform.approvals.decide |
| `01_backend/tests/Feature/PortalHostSeparationTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ProductCatalogTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ProductionReportedDoorsGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ReadOnlyAuditorTest.php` | hasPlatformPermission, PlatformRoleService |
| `01_backend/tests/Feature/ReceiptNumbersTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ReconciliationDivergenceRegressionTest.php` | maker_admin_id |
| `01_backend/tests/Feature/ReconciliationScreenTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ReportOperationsTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ReviewQueueTest.php` | hasPlatformPermission, PlatformRoleService, platform.approvals.decide |
| `01_backend/tests/Feature/SafePaymentAdminAuditTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/SafePaymentEvidenceTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/SafePaymentRegressionTest.php` | FourEyesService, FOUR_EYES_VIOLATION, PlatformRoleService |
| `01_backend/tests/Feature/SaherAutoFixQuarantineTest.php` | hasPlatformPermission, PlatformRoleService |
| `01_backend/tests/Feature/SaherFoundationTest.php` | hasPlatformPermission, PlatformRoleService |
| `01_backend/tests/Feature/SaherRemediationWorkflowTest.php` | hasPlatformPermission, PlatformRoleService |
| `01_backend/tests/Feature/SaherRulingGuardTest.php` | hasPlatformPermission |
| `01_backend/tests/Feature/SecurityAnalystRoleTest.php` | hasPlatformPermission, PlatformRoleService |
| `01_backend/tests/Feature/SecurityEventsPageRegressionTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/SecuritySweepGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/SettlementDualApprovalTest.php` | FOUR_EYES_VIOLATION |
| `01_backend/tests/Feature/SettlementFourEyesTest.php` | FOUR_EYES_VIOLATION |
| `01_backend/tests/Feature/StolenPhonePinRecoveryShieldTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/SupervisionPanelTest.php` | maker_admin_id |
| `01_backend/tests/Feature/SupportConsoleWebTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/SupportDiagnosticJourneyGuardTest.php` | hasPlatformPermission |
| `01_backend/tests/Feature/SupportPlaybookCatalogGuardTest.php` | hasPlatformPermission |
| `01_backend/tests/Feature/TreasuryMakerCheckerTest.php` | SELF_APPROVAL_FORBIDDEN |
| `01_backend/tests/Feature/UnifiedVerificationCenterTest.php` | platform.approvals.decide |
| `01_backend/tests/Feature/VaultMoneyFlowHoldsAndIntegrityTest.php` | SELF_APPROVAL_FORBIDDEN |
| `01_backend/tests/Feature/WdProbeTest.php` | hasPlatformPermission, PlatformRoleService |
| `01_backend/tests/Feature/WhatsappMoneyLimitTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/WithdrawDoubleDecisionGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/WomenTierThreeTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ZoneCommandGuardTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ZoneControlPanelTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ZoneEnforcementGapsTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ZoneOverrideProvenanceTest.php` | PlatformRoleService |
| `01_backend/tests/Feature/ZonePermissionGuardTest.php` | hasPlatformPermission, PlatformRoleService |
| `01_backend/tests/Unit/OwnerActionPolicyTest.php` | pinned-tree |
