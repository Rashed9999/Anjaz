# Amial Pay production branch migration

## Current state

- Production/default branch: `claude/project-code-review-yjagv`.
- Verified production candidate: `main`.
- Initial `main` ref: `6fc9dbe6d5b4009dd80f3a54fe795e5a611b8188`.
- At creation, `main` and the current production branch were identical.
- Coolify production source is still documented and configured for the old branch.
- The deployment and stable Android publication jobs remain pinned to the old branch.
- `main` is not yet protected and is not yet the repository default branch.

## Safe migration stages

1. Create `main` from the exact, verified production commit. Do not delete or
   rename the old branch during the migration.
2. Run the complete CI gate on `main`. APK candidate builds may run, but
   production deployment and public Android publication stay disabled there.
3. Update and validate branch-specific tests, workflow filters and local git
   guardrails without weakening any security or financial controls.
4. In GitHub repository settings, make `main` the default branch and enable
   branch protection: require pull requests, required CI checks, up-to-date
   branches, and block force pushes and branch deletion. Do not allow direct
   pushes to `main`.
5. In Coolify, change the production application's source branch to `main`
   without changing environment variables, credentials, database resources,
   volumes, domains, or backup settings. Confirm the selected repository and
   branch using read-only inspection.
6. Only after steps 4–5 are verified, update the production deployment and
   stable Android publication gates to `main`, then run the full CI gate.
7. Perform an approved deployment with a current backup and a documented
   rollback revision. Verify the deployed commit SHA, application health,
   critical web/API paths, queue and scheduler health. Do not run real-money
   transactions or destructive database operations.
8. Keep the old branch as a rollback reference until the new production path
   has passed its observation window. Delete old branches only after a
   separate reachability and unique-commit audit.

## Current migration boundary

This commit prepares CI and local guardrails for `main`. It deliberately does
not switch the default branch, change Coolify, alter secrets, publish a public
APK release, or deploy production. Those actions require settings/API access
and independent verification that are not available through the current
GitHub read/write connector.
