# Platform owner authority — rollout and safety boundary

The only owner identity is the existing server-side AMIAL_CONTROL_OWNER_ID.
No first-admin fallback, role-name inference, request parameter, or client-side flag grants ownership.
The account must exist, be active and be a platform administrator.
All registered PlatformAccessTabs permissions are effective for that identity regardless of staff tab assignments. Unknown codes remain denied.
Staff role assignment and ordinary authentication remain unchanged.

## Direct decisions (separate from permission grants)
Existing ControlCenterService supports owner TOTP + reason + revision + critical audit.
PR #119 adds charity organization and campaign owner decisions; reconcile on merge.
Do not use isPlatformOwner as a blanket bypass of approval or financial guards.
Remaining paths require explicit operation-specific owner directives, fresh step-up, reason, locked state, audit, replay/idempotency tests, and independent checks required by law or external providers.

Review inventory:
- ApprovalService: unfreeze, security hold, PIN recovery, closure/deceased, treasury issuance, profit distribution, vault legal holds and export. Preserve customer identity, coverage and legal-hold checks.
- FourEyesService and DisputeController: dispute evidence and financial resolution.
- CharityService: settlement payout (not covered by charity approval PR).
- AgentDailySettlementService, AgentSettlementEngine, UniversalSettlementService, CreditSourceSettlementService: settlement states and ledger.
- ReviewQueueController: review decision vs actual operational execution.
- OperatorRolesController: owner identity cannot be assigned via staff forms; protect owner recovery separately.
- MuwathaqOpeningApprovalController: identity/evidence and compliance.

This increment establishes central permissions, not completion of all direct decision paths. Verify production owner configuration and test each affected route before claiming full operational coverage.

## General approval policy implementation
OwnerDirectiveService verifies configured owner, fresh TOTP, reason and current locked identity. ApprovalService now explicitly classifies every existing action. Direct owner approval for unfreeze, PIN recovery (existing customer evidence/email checks retained), and closure (existing preflight retained). Owner may reject own pending requests with step-up. Issuance, profit distribution, security-hold clearance, deceased decisions and vault legal/export approvals retain independent review pending a verified replacement control. This is an explicit safety boundary, not 100% operational completion. Support console and API use the same policy. No blanket bypass.
