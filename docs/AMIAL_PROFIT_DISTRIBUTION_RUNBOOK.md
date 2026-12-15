# AMIAL-PROFIT-DISTRIBUTION — operational and release gate

## Scope
YER only. The fees page distinguishes fee revenue (after agent commission, before operating expenses) from cumulative ledger earnings and actual distributable funds. Historical register discrepancies are reported, not corrected automatically.

## Eligibility
The theoretical allocation cap is the minimum of settled platform fees minus prior allocations, cumulative posted revenue less expenses minus prior allocations, and Treasury cash/bank balance minus ALL posted liabilities and the configured positive reserve. Negative caps become zero. Fee register, platform fee ledger, cached ledger balances, wallet balances and journal balancing must agree. This deliberately blocks legacy unbackfilled records and does not assert that physical bank cash has been independently verified.

## Workflow
1. Finance verifies bank statements, legal distribution authority, liabilities, actual customer safeguarding, taxes, reserves, and the beneficiary outside the application.
2. The owner opens the dedicated /admin/amial/fees/profits page (also linked from the fees center), reviews the live assessment and readiness blockers, and submits the amount, unique decision reference, and reason.
3. In team governance mode, a different active finance-authorized administrator with approval permission must approve. In solo governance mode, when the configured owner has confirmed 2FA, the withdrawal form accepts a fresh TOTP or recovery code and creates plus approves the owner's allocation in the same database transaction; the owner does not submit a second approval. The proof is bound to the exact approval payload, owner identity, and locked governance revision. Both modes recheck the financial assessment and write Dr PLATFORM_PROFIT_DISTRIBUTIONS / Cr PLATFORM_PROFIT_PAYABLE in one transaction with critical audit. If the owner has not completed 2FA, the direct path is unavailable.
4. The application does not send a bank transfer. The owner or authorized treasury operator performs the external payment through the approved bank/cash procedure. The screen must never imply that an allocation request itself moved money.
5. Only after the external transfer has actually occurred, submit a payment-record request with the allocation ID, source cash account, unique bank/cash evidence reference, and reason. Team mode requires a different authorized checker; in solo mode the configured owner can enter a fresh action-bound TOTP/recovery code on the payment form and record the payment in the same transaction. The service records Dr PLATFORM_PROFIT_PAYABLE / Cr TREASURY_BANK or TREASURY_CASH_RESERVE. Owner confirmation is an attestation and does not replace a real bank statement or transfer receipt. One full payment per allocation; partial payouts and automated reversals are not implemented.
6. Duplicate references and duplicate completed allocations are rejected. Any unresolved discrepancy requires investigation, never a silent balance correction.

## Production activation
Default disabled. Do not enable before full CI, real MySQL concurrency and failure-injection tests, reconciliation against production-like records, finance and regulatory approval, independent confirmation of actual cash and reserves, access review, tested external disbursement procedure, and backup/recovery evidence. Configure the approved beneficiary reference and a positive YER reserve in the panel's profit.distribution operational setting after the owner step-up; the panel is the source of truth and legacy environment values are fallback only. Do not put bank credentials or full personal account details in reference fields.

No production credentials, pricing, customer balances, merchant/POS or live deployment were changed. The tests use synthetic ledger records, not live money.
