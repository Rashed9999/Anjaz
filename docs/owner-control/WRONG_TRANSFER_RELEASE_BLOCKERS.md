# Wrong transfer release blockers and fail-closed protection

Automatic receivable collection is prohibited in this candidate: no background
wallet debit path, no new authorization, no environment or owner override.
Legacy consent is ineffective and revocable. Outstanding amounts, claim-specific
holds, objections, notices and expiry releases remain intact. UI and legacy API
report the restriction explicitly. CI results must be verified on this commit.

Remaining conditions for automatic collection (not satisfied by this patch):
- Verified funding provenance, protected-income exclusions, wallet-wide caps
  across claims, lawful authority, effective notice and remedy. Consent alone
  is insufficient. A separately reviewed settlement flow is needed.
- Initial hold: now requires the exact posted original YER credit/debit pair;
  all later debits reduce the conservative remaining amount and later credits
  never replenish it. Missing/ambiguous evidence or ledger mismatch means no hold.
  Legacy unproven holds may be released but not captured. This is a technical
  lower bound, not legal approval or universal source-of-funds classification.
- Explicit recipient acknowledgment of the latest actionable notice (not read-all or
  provider acceptance) starts a 24-hour response window. No automatic hold extension.
  This is recorded evidence, not legal service or approval. Local legal review remains necessary.
- One-time voluntary settlement now requires recipient authentication, PIN, exact outstanding
  amount, idempotency and the ordinary transfer safeguards. No automatic collection mandate.
- Unsupported currency/type and misclassified claims are referred to a persistent support ticket linked to the original local transaction, without moving funds. Actual external provider recall still requires a verified provider API, contractual authority and reconciliation; no provider operation is simulated.
- Verify authenticated Flutter/backend journeys, notification delivery and
  real production configuration before public financial launch.

## Recovery policy publication
The release publishes the documented recovery policy once through the existing legal terms versioning and acceptance tables, preserving prior terms and acceptance history. Both production entrypoints invoke the command before serving requests. Public terms use the current published Arabic version; existing English terms receive the equivalent section. Voluntary settlement requires current terms acceptance, while notice acknowledgment and objections remain accessible. Policy acceptance is not consent to a specific claim or automatic deduction. This technical publication does not establish external regulatory approval.
