# Private SMS operations — phase 2 (2026-12-04)

This increment uses the existing private SMSGate provider and challenge schema.
No production activation, scheduler or real-message test is authorized by this change.

## Operational workflow

- `php artisan amial:smsgate:health` checks authenticated device listing only, reports sanitized counts and the gateway-reported state. Active is not proof of SIM balance, recent heartbeat, or carrier delivery.
- `php artisan amial:smsgate:health --reconcile --limit=25` additionally rechecks saved provider references for unexpired, unconsumed, unverified direct opening/activation SMS challenges. Maximum 100 per invocation. No POST, no resend, no new challenge, no extension of expiry.
- A pending/ambiguous response is unknown, never carrier-delivered. A successful delivery receipt is distinct from OTP verification. The old boolean provider method remains compatible.
- Missing provider reference after an ambiguous POST cannot be reconciled automatically. Do not replay the POST; investigate the gateway, then allow the existing OTP resend policy to apply.
- The command must not be scheduled until tested with the production-compatible gateway schema and approved retention, load, audit and access policies.

## Remaining release gates

1. Full CI and independent security review; cross-repository opening and activation journeys.
2. Verify gateway device status schema and lastSeen semantics on an authorized read-only connection; add heartbeat thresholds, independent alerting, SIM balance and spare-device plan.
3. Extend durable attempt records to registry/legacy/email-fallback paths and explicitly model uncertain results before changing fallback policy. The current compatibility boolean still collapses unknown and failure for those callers.
4. Preserve the approved purpose-specific recovery policy: no proof sent to a lost phone. Inventory routes and review SMS-first enrollment policy before switching any legacy preference. No WhatsApp or financial configuration changes in this increment.
5. Design immutable, privacy-minimized communication history, versioned templates and audit integration. Never archive OTP text, secret keys, or unrestricted personal data.
6. Test real SMS and outage recovery only in an approved isolated environment using a designated test recipient. No production deployment in this increment.
