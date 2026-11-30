# FOODEX ↔ Arkan — Sync schedules and reports

Authority: Issue #4419 and Draft PR #4420. This code does not approve any actual Arkan SQL Server connection, import, or production deployment.

## Placement and access

Reuse Admin Hub → Settings → Arkan Integration (/admin/settings/arkan) with page tabs for Connection, Sync schedules (?tab=schedules), and Sync reports (?tab=reports). The schedule tab allows a B2B store, source environment, domain, preview/apply mode, interval, optional first run date/time and emergency disable. The report tab uses existing persisted arkan_sync_runs records with date, environment, wholesale store, domain and status filters, counts, and server pagination. Only SUPER_ADMIN has access. The canonical Dashboard shell and AR/RTL + EN/LTR remain shared.

## Cadence

Each supported domain (customers, products, representatives, assignments) may use intervals of 1, 5, 15, 30, 60, 180, 360, 720 or 1440 minutes. Optional first-run time uses Asia/Kuwait, persists in UTC and anchors subsequent runs; missed windows are skipped, not replayed. Product schedules require a verified B2B catalog/base unit. Independent stock/invoice/transfer feeds are not implemented and must not be represented as working until source and warehouse semantics pass owner approval.

## Safety and hosting

FOODEX's existing SchedulerRuntime provisions managed cron when hosting permissions allow and has a request heartbeat fallback. The additive foodex:arkan-dispatch-due command is registered with the existing one-minute Laravel scheduler. It never reads Arkan while approval or connection gates are OFF.

Approved scheduled source work additionally requires an asynchronous Redis queue and a working hosted worker, with Redis retry_after greater than 250 seconds (recommended REDIS_QUEUE_RETRY_AFTER=360) and adequate worker timeout. The default QUEUE_CONNECTION=sync deliberately disables dispatch so no lengthy SQL Server task runs inline on cPanel. Cron/heartbeat alone cannot prove worker availability. The hosting/installer needs to provision and verify this infrastructure without requesting Composer/Artisan/NPM commands from the end user.

The separate ARKAN_SCHEDULED_APPLY_APPROVED switch defaults OFF: permission for read-only source trials is not permission for unattended imports. The Super Admin can disable a schedule immediately; queued tokens are invalidated and ongoing coordinator runs recheck validity before each page. A job stuck over 10 minutes becomes stalled for operator reconciliation, never automatic blind retry.

## Audit and acceptance

arkan_sync_schedules stores scope, cadence, status, timestamps and codes, never credentials. arkan_sync_runs adds optional schedule and store scopes, retaining immutable status/summary. Reported queued/configured does not imply success.

Acceptance requires Super Admin authorization, independently configured cadences, start-time alignment, scoped reports, pagination, AR/EN, Redis/approval OFF tests, queue dispatch and emergency stop tests, exact-head CI, separately authorized read-only restored SQL Server ↔ Connector parity and source provenance trials, and final signed Setup/Update ZIP install/upgrade/recovery evidence. PR #4420 stays Draft until gated acceptance.
