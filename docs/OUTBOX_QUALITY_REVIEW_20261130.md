# Outbox quality review — 2026-11-30

Candidate baseline: a8a2f9a802661272398d9edee85260cadd5657cc (PR #85).
This patch is **not release approval**. Existing synchronous OTP issuance,
approval policy and production settings are unchanged.

## Implemented in this review candidate (tests pending CI)

- Authenticated encryption of recipient and payload using the Laravel application
  encryption key; new writes never populate legacy plaintext fields. Migration
  encrypts existing plaintext and quarantines non-final legacy rows. Retain
  encryption keys for restoration and plan coordinated rotation. Dedupe identity
  is a stable hash of an opaque non-PII event key, independent of encryption keys;
  comparison decrypts the original intent and fails closed if the key is missing.
- Stable caller event key is mandatory for financial priority. A unique digest
  enforces deduplication across key rotation; different contents under the
  same key fail explicitly.
- Claim token fencing and separate pre-send/sending states. A stale pre-send
  claim may be reclaimed, but an in-flight/ambiguous delivery is quarantined
  as uncertain, not automatically retried or sent through another provider.
  A late positive response may settle the same claim. This is **not exactly-once
  network delivery**; provider-level idempotency and reconciliation are needed.
- Email free text uses the registered Resend provider; financial text is not
  sent via OTP templates. Only a free-text-capable provider may send.
  Positive legacy sent status means provider acknowledgment, not delivery.
- Monitoring includes sending/uncertain; command reports uncertainty.
- Existing provider count guards retain all checks and include Resend. The two
  failing checks in run 46456299120 expected 12 providers; both now expect 13,
  with the registry guard explicitly requiring email:resend.
- Eight new regression cases cover encryption, stable financial event keys,
  conflicting reuse, stale ownership, ambiguous delivery, registry email
  path (HTTP fake), and legacy plaintext refusal. CI must prove them.

## Release blockers still open

1. Provider-specific idempotency/reconciliation and audited operator resolution
   of uncertain deliveries; classify definite rejection versus ambiguity.
2. Test encryption-key rotation and restoration. Define key lifecycle,
   retention, purge, backup/restore, PII access controls, secret redaction and
   security audit coverage for all outbox states.
3. Wire actual event producers inside business transactions; verify workers,
   throughput, priority isolation and starvation under load. Do not activate
   an outbox scheduler or real financial producer yet.
4. Complete email OTP registry integration without losing purpose-specific
   templates, provider IDs or verified delivery webhooks. Do not queue live OTP
   in the generic free-text outbox. Push/in-app and SMS free-text remain
   unsupported until verified.
5. Verify final integration SHA, full cross-repository onboarding/tier journeys,
   production-like RTO/RPO with synthetic or approved de-identified data, and
   resolve every required CI regression.
6. Production rollout and SMSGate activation remain disabled until owner
   approval and evidence. No deployment initiated here.
