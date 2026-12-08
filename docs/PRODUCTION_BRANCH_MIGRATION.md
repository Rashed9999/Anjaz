# Amial Pay production branch migration

## Verified state — 8 December 2026

- GitHub default branch: `main`.
- The GitHub branch metadata reports `main` as protected, with seven required CI status contexts.
- The latest full CI run inspected on `main` was commit `c58570f9a0e42ea1723bf239a9d6a31dbd58e72d`.
- That run completed the structural checks, dependency audit, backend suite, Flutter checks, both Docker image builds, and Android build.
- Backend result: 4,763 passed, 59,698 assertions, 18 risky and 14 skipped.
- The signed installable APK and Google Play bundle artifacts were produced.
- The Coolify deployment and public Android publication jobs were skipped because their conditions still referenced the former branch `claude/project-code-review-yjagv`.
- The 7 December Coolify session recorded that the production source was changed to `main`; this session cannot independently read the live Coolify settings. The deployment job performs that check before it sends a deployment request.

## Current change

The production deployment and stable Android publication gates are being aligned with the protected `main` branch. The workflow's mocked deployment test data is aligned with `main` as well. The operator screen is also corrected: legacy roles are preselected for legacy accounts, while accounts using individual permission grants no longer show a role selector that cannot affect their authorization. The old POS-manager list is labelled accurately instead of being presented as the platform RBAC matrix.

The deployment job remains fail-closed: it verifies the repository, configured Coolify branch, current GitHub head, deployment receipt, deployed commit SHA, and healthy application status. A mismatch or missing credential must fail the job rather than deploy an unverified revision.

## Safe operating sequence

1. Keep the former production branch as a rollback reference; do not delete it during this migration.
2. Merge the gate-alignment change only after the required pull-request CI checks pass.
3. On the resulting push to `main`, let the complete CI gate run. The Coolify job will read the live application configuration and refuse to deploy if it is not configured for `main`.
4. Confirm the Coolify job reports the exact tested commit SHA and `running:healthy`; a successful build alone is not deployment proof.
5. Confirm the Android publication job verifies the APK checksum and publishes the stable download only for that same `main` commit.
6. Verify critical web/API paths, queue and scheduler health, and the rollback revision. Do not run real-money transactions or destructive database operations.
7. Retain the old branch until the new production path has passed its observation window. Delete old branches only after a separate reachability and unique-commit audit.

## Remaining independent production requirements

- Confirm a current, restorable external backup destination. GitHub CI does not prove that production backups are configured or restorable.
- Complete a live, role-by-role admin UI check in the production panel; backend authorization tests do not replace visual and operator workflow verification.
- Keep the external security review, multi-node capacity test, and licensed-partner/regulatory requirements separate from CI status.
