# AMIAL Messaging — release gate (2026-12-04)

## Increment 3

Based on PR #99, with PR #98 independently required. Do not merge against the deployment branch until both prerequisites are integrated and the final SHA is retested.

- Private SMS: ambiguous outcomes stop automatic provider/channel fallback; legacy dispatchers retain their error contract. Existing approved email-only identity/recovery paths and explicit email activation remain available. No default WhatsApp preference change.
- Template: versioned built-in six-digit OTP template. Existing configured private template remains compatible; no unrestricted template editing or free-text/campaign send.
- Transport: HTTPS only, no embedded credentials/query/fragment, no public default endpoint, no redirects, bounded polling; SMS transport exception text is redacted.
- Operations journal: opt-in, append-only application events, start/outcome, duration, version and opaque reference digest. No OTP, recipient, credentials or raw provider reference. A started event without outcome is not proof of a failed send. This is operational metadata, not a financial archive, and is not yet immutable at DB permission level.
- Health: authenticated device listing, reported active and recent heartbeat; missing/invalid timestamps are not healthy. Opt-in two-minute scheduler, cache snapshot, warning log on state transitions. No automatic resend or external alert delivery. Administration shows aggregate counters and timestamps only.
- Reconciliation: phase 2 command rechecks direct opening/activation challenges with saved provider IDs, not other legacy or registry attempts. Hash in the journal cannot be used to query the provider.

## Rollout (operator approval required)

1. Run CI on integrated SHA, verify the new migration and rollback against a disposable database, and test cache locks, monitor scheduling, journal writes outside business transactions, and route authorization.
2. On an approved isolated environment, validate actual gateway schema and lastSeen behavior, no SIM/network/phone outage, stale heartbeats, ambiguous POST and delayed delivery. Measure p50/p95 with redacted evidence. Test all customer registration/activation journeys with Motheq, recovery, and explicit email fallback. Verify legacy callers do not claim success on unknown.
3. Agree legal/operational retention, access, database append-only permissions, backup and restore before enabling journal; connect a separate authenticated alert destination and prove alert delivery. Establish SIM balance, battery/power and spare phone monitoring using actual device capabilities; do not infer from heartbeat. Do not send production OTP as a health probe.
4. Set AMIAL_SMS_JOURNAL_ENABLED / AMIAL_SMS_MONITOR_ENABLED only after approval; default false. Confirm no existing settings are overwritten. No change to AMIAL_SMSGATE_ENABLED, payment/fee logic, or WhatsApp preference.
5. To roll back operational monitoring, disable the two flags and stop its schedule; retain records per policy. Never use a demo OTP to recover service. Do not roll back the archive migration by dropping recorded production evidence.

## Remaining independent blockers

- Actual device SIM balance/battery telemetry and secondary physical device depend on provider/hardware capabilities.
- External alerts, governed editable template versions, authenticated webhook receipts, durable provider references for legacy and registry attempts, full Vault integration, and production-like load/recovery tests remain unverified or not implemented. No arbitrary message campaigns.
- Review every old add-on SMS path before changing its routing; the direct OTP budget remains unchanged. No production deployment or live SMS was performed by this PR.
