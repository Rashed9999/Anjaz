# AMIAL-PROFIT-DISTRIBUTION — operational and release gate

## Scope
YER only. The fees page distinguishes fee revenue (after agent commission, before operating expenses) from cumulative ledger earnings and actual distributable funds. Historical register discrepancies are reported, not corrected automatically.

## Eligibility
The theoretical allocation cap is the minimum of settled platform fees minus prior allocations, cumulative posted revenue less expenses minus prior allocations, and Treasury cash/bank balance minus ALL posted liabilities and the configured positive reserve. Negative caps become zero. Fee register, platform fee ledger, cached ledger balances, wallet balances and journal balancing must agree. This deliberately blocks legacy unbackfilled records and does not assert that physical bank cash has been independently verified.

## Workflow
1. Finance verifies bank statements, legal distribution authority, liabilities, actual customer safeguarding, taxes, reserves, and beneficiary outside the application.
2. On /admin/amial/fees/profit a permitted operator submits amount, decision reference and reason.
3. A different active finance-authorized admin with approval permission approves. The service rechecks financial conditions and writes Dr PLATFORM_PROFIT_DISTRIBUTIONS / Cr PLATFORM_PROFIT_PAYABLE in one transaction with critical audit.
4. An authorized treasury operator performs the external payment under the separately approved operating procedure. There is no bank integration or automated cash transfer in this feature.
5. Once independent bank/cash evidence exists, submit a payment-record request with the allocation ID, source cash account, unique evidence reference and reason. A different authorized checker verifies actual evidence and approves. The service records Dr PLATFORM_PROFIT_PAYABLE / Cr TREASURY_BANK or TREASURY_CASH_RESERVE. One full payment per allocation; partial payouts and automated reversals are not implemented.
6. Duplicate references and duplicate completed allocations are rejected. Any unresolved discrepancy requires investigation, never a silent balance correction.

## Production activation
Default disabled. Do not enable before full CI, real MySQL concurrency and failure-injection tests, reconciliation against production-like records, finance and regulatory approval, independent confirmation of actual cash and reserves, access review, tested external disbursement procedure, and backup/recovery evidence. Set AMIAL_PROFIT_DISTRIBUTION_ENABLED only after those gates; explicitly configure AMIAL_PROFIT_MINIMUM_RESERVE (>0 YER) and AMIAL_PROFIT_BENEFICIARY_REFERENCE (opaque approved beneficiary identifier). Do not put bank credentials or personal account details in reference fields.

No production credentials, pricing, customer balances, merchant/POS or live deployment were changed. The tests use synthetic ledger records, not live money.
