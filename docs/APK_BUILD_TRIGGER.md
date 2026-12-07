# Android builds

GitHub Actions builds the ARM64 APK on Linux for pull requests targeting both
`main` and the currently deployed branch
`claude/project-code-review-yjagv`. Review the backend, Flutter, dependency
audit, Docker and Android job results before merging.

During the staged production-branch migration, pushes to `main` run the
candidate build and upload its run artifact, but they do **not** publish the
stable public Android release and do **not** trigger Coolify production
deployment. Those two production actions remain pinned to the currently
verified Coolify branch until the repository default branch, branch protection,
and Coolify source branch are changed together and verified.

The artifact name identifies its signing mode and source revision. Updating an
existing installation requires the same signing certificate. The manual APK
build and the `[build-apk]` push trigger remain available.
