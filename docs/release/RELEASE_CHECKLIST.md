# FOODEX Production Release Checklist

## Latest owner-reported live production version (as of 2026-11-30)

- Production site: **https://foodex.50sols.com**.
- **Version last uploaded on site: 1.0.127** (owner attestation, 2026-11-30; not independently checked from the live host).
- **Next intended production release: 1.0.128** — not built/deployed by this documentation entry.
- Historical proof, caveats and 1.0.127 → 1.0.128 upgrade boundary: [Production Version Baseline — 2026-11-30](PRODUCTION_VERSION_BASELINE_2026-11-30.md), Issue #4417.
- Keep root `VERSION` and release artifacts at `1.0.127` until a separately approved and CI-tested 1.0.128 release.

This checklist is the release evidence required by PC-19. A release is not production-ready until every applicable item is backed by a passing CI result or recorded deployment evidence.

Evidence convention:
- `[x]` means the repository/CI requirement has concrete merged evidence.
- `[ ]` means production/staging-specific evidence or release-owner input is still required.
- Validation-only mobile artifacts do not count as signed/store-ready production binaries.

## Platform and data

- [x] Clean install completes through the First-Run Installer and writes its install lock only after successful completion. Evidence: #124 / PR #130 production-services acceptance on disposable MySQL/MariaDB/Redis.
- [ ] Upgrade from the previous supported release completes through Update Center. CI validates a real updater package fixture, but the exact previous supported production release package is still required for rehearsal.
- [ ] Database migrations complete on a production-like copy and rollback safety is verified before maintenance mode exits. Disposable MySQL/MariaDB recovery is green; target staging/production-copy evidence remains required.
- [x] Minimum production bootstrap/reference data is present without demo credentials or sample customer data. Evidence: #124 production-services acceptance.

## Update safety and observability

- [x] Update package integrity/compatibility preflight passes in automated updater acceptance.
- [x] File and database backup completes before release extraction/migration in disposable MySQL/MariaDB acceptance.
- [x] Post-update health check passes for application, database and writable storage in automated acceptance.
- [x] Rollback restores files and database for the tested failure path; #128 keeps maintenance enabled when rollback itself cannot complete safely.
- [x] Correlation IDs and structured server error logs are covered by merged production-readiness/backend validation without exposing sensitive details.
- [x] Incremental updates force-include the autonomous scheduler runtime, installer/updater cron hooks and canonical FOODEX brand asset; release CI fails when any recovery-critical file is missing. Evidence: #462.
- [x] Scheduled features do not depend on operator-created cron entries: managed cron is auto-provisioned when permitted and the application heartbeat remains the restricted-host fallback. Evidence: #451 and #462.

## API, authorization and security

- [x] OpenAPI contract tests pass and the published contract matches implemented v1 routes in required backend validation.
- [x] No unresolved P0/P1 authorization, store-isolation, B2B/B2C channel-isolation or security defects remain in the current approved execution queue after RC-03 finalization.
- [x] Critical mutations remain permission checked and audited by the merged authorization/action-wiring suites.
- [ ] Production secrets are supplied through environment configuration and are not committed to the repository. Repository policy prevents committing credentials; actual production values remain an external release input.

## Mobile release validation

- [x] Customer App Android release build/validation passes. #133/#138 verify release build, checksum, INTERNET permission and FOODEX native label.
- [x] Customer App iOS no-codesign release validation passes; #161 verifies the FOODEX native display name. Production signing remains external.
- [x] Driver App Android release build/validation passes. #133/#138 verify release build, checksum, INTERNET permission and FOODEX Driver native label.
- [x] Driver App iOS no-codesign release validation passes; #161 verifies the FOODEX Driver native display name. Production signing remains external.
- [x] Mobile Version Policy returns supported/minimum versions and update behavior from the backend rather than embedded business rules.
- [x] Arabic RTL and English LTR acceptance journeys are covered by merged cross-surface/mobile tests.

## Preview runtime distribution

- [x] Customer and Driver shared Flutter Web preview runtimes are built from the real app entrypoints with `shared-flutter-v1` and canonical `/preview/customer/` / `/preview/driver/` base hrefs.
- [x] The normal Dashboard update workflow stages both compiled runtime trees under `backend/public/preview/` and includes them in every generated `FOODEX-Update.zip`; package verification fails if index, Dart JS, Flutter bootstrap or assets are missing.
- [x] Standard same-origin installations require no separate preview deployment or preview-specific `.env` wiring: Dashboard configuration defaults to `APP_URL`, while explicit `FOODEX_*_PREVIEW_*` overrides remain available for advanced/external hosting.
- [x] The standalone preview-distribution workflow remains available for optional external hosting and production smoke evidence; it is not required for the standard Update Center path.

## Final release gate

- [x] Repository Policy, backend validation, Customer Flutter validation, Driver Flutter validation and required-ci-gate are green on release-evidence PR #172.
- [x] PC-18 cross-surface E2E acceptance is merged and green.
- [x] VERSION and release notes identify the exact release being promoted. Evidence: #178 synchronizes root/mobile version metadata to FOODEX 1.0.0 and adds canonical release notes/changelog validation.
- [ ] Deployment owner records the production/staging backup identifier, health-check result and rollback decision point.
- [ ] Production HTTPS API endpoint, Customer/Driver application and bundle IDs, Android signing and Apple signing inputs are supplied securely and final install/device acceptance passes.

## External closure inputs

Release/deployment closure is intentionally blocked rather than guessed until these concrete inputs exist:

1. Exact previous supported FOODEX release package/version for the real upgrade rehearsal.
2. Target staging/production environment and production HTTPS API URL.
3. Approved Customer Android applicationId and iOS bundle ID.
4. Approved Driver Android applicationId and iOS bundle ID.
5. Android production signing configuration and Apple signing team/certificates/profiles.
6. Production/staging backup identifier plus post-deploy health-check and rollback decision evidence.
7. Final physical-device installation/runtime acceptance for both mobile binaries.

See `docs/testing/PRODUCTION_SERVICES_ACCEPTANCE.md` and `docs/testing/MOBILE_RELEASE_VALIDATION.md` for the exact boundary between automated validation and production evidence.
