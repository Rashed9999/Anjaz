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
- Initial hold provenance: the original-claim hold still uses available wallet
  balance and needs a separate source-level policy review.
- The 24-hour minimum response opportunity is not proof of delivery or a
  statutory deadline. Local legal review of holds, notice, objections, time
  limits, reversal, privacy and retention remains necessary.
- Foreign-currency and external transfers need authoritative ledger currency,
  provider recall and reconciliation. Specialist routing remains pending.
- Verify authenticated Flutter/backend journeys, notification delivery and
  real production configuration before public financial launch.
