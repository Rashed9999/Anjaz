# Owner control — increment 1

Scope: Client, Agent, Muwathaq, and shared platform administration. Merchant functionality remains frozen/deferred; no merchant state changes.

Baseline: be2c2a2f44b0cd59a995c1ff5e665d41f81a4945 (#120).

## Implemented in this increment
- OwnerActionPolicy: explicit 11 approval types and 15 documentary review areas, distinct approval/rejection action keys. Unknown solo actions fail closed. Guarded and hard-invariant approvals remain independent.
- OwnerDirectiveService: request-local proof bound to actor, registered action, reason and subject snapshot, checked under lock. Existing legacy verification callers remain unchanged.
- ApprovalService: consumes central policy; owner direct approval cannot target own user; preserves support API's direct/independent projection.
- ReviewQueueController and review-queue.blade.php: real owner decision for documentary review files only; missing maker evidence still denies. Staff separation, revisions, critical audit, event history and no-money boundary preserved.
- Owner code excluded from flashed validation input. Tests cover policy and documentary paths.

## Explicitly not complete
No generic FourEyes bypass, no financial guarded execution, no solo/team switch, no changes to ServiceControlRegistry, no new merchant capability. Existing financial, legal, KYC and external independent-review requirements remain. Review approval is not a domain action. Other operational actions (cancel/close of another person's file, service control, device unblocking, recovery, etc.) need separate classification and traceability before wiring. This registry covers these two engines only; it is not a global route inventory.

## Acceptance
Run focused and full CI, verify rejection of staff and stale/mismatched proof, audit rollback, real owner account on staging, and exact deployment revision. Do not claim production coverage from static inspection or CI alone.
