# Climate Gateway 0.5.13-dev validation

Baseline: released 0.5.12-dev archive. Scope: persistent provider pause/resume, cached inventory status, disabled forecasts and physical-write guard, migration 010 and upgrade revision 17. No change to the enabled-provider heating forecast or CoCoS control algorithm.

## Passed locally

- PHP 8.4.24 syntax validation: 36 files.
- All 15 top-level PHP regression scripts, including provider pause tests with mock PDO: enabled defaults, shared-home routing, stored authorization visibility, stale inventory, unavailable forecasts, tenant-scoped lock/write/release, unknown account and busy-lock rejection, monitoring pause race and real Tado dispatch guards against start, poll, refresh and physical control before any network operation.
- Both JavaScript regression scripts, Node 22.16.0; app.js syntax.
- Playwright Chromium main-page fixtures: dark desktop, light desktop, dark mobile. All five pages, existing add/rename/authorize/disconnect workflows and new popup switch/card enable actions; disabled refresh and authorization, retained connected state, other provider unaffected. Simulated API only.
- Bash syntax of install.sh, migrate.sh and upgrade revision 17. Extracted migration selector tested for migration 010 recognition and unrelated errors rejected.
- Migration 010 adds one NOT NULL column with default 1; reviewed SQL and migration inspection logic. Existing schema is not otherwise changed.

## Not executed / limitations

- No disposable MySQL/Percona DSN or PDO MySQL driver available. The database integration test refused to run without its required isolated database. It has been extended for migration 010, credential/cache preservation, tenant isolation and shared-home fallback; actual database DDL and integration assertions are unverified.
- No live Tado calls, live server deployment, full systemd/Apache reload or end-to-end upgrade revision 17 execution. PHP 8.2 runtime not tested. Separate browser audit and room-design fixtures were not rerun; main-page fixture covers the audit page.
- Pausing is not a physical heating-off command. Existing Tado schedules and equipment continue independently. A provider may require reauthorization if credentials expire while paused. Re-enabling respects quota and existing retry cooldowns. Cached data is retained, explicitly marked stale while paused, and forecasts return null. External consumers must respect stale markers.
- Migration requires quiescing only Climate Gateway traffic and stopping/draining the monitoring timer/service; restore its previous timer state manually after successful migration. Older versions ignore the pause flag and are not safe downgrade targets. No GitHub publication performed here.
