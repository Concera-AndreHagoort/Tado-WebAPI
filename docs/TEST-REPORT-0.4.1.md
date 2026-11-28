# v0.4.1-dev development candidate — test report

Baseline: uploaded climate-gateway-v0.4.0-dev.tar.gz, SHA256
`077daa45308bca02dfb64b62143020b4dfbcfad4edbf4e901bbea4be1b493e96`.
All 63 baseline file contents compared byte-for-byte to the local baseline
commit; migrations 001–007 unchanged. Key GitHub dev blobs (public/index.php,
src/Tado.php, public/app.js) match the baseline. No GitHub write or deployment.

## Executed in the isolated build environment

| Command/check | Result |
|---|---|
| `find src public bin tests -name '*.php' -exec php -l {} \;` | Passed, PHP 8.4.24 |
| `for t in tests/*.php; do php "$t" || exit 1; done` | Passed: all 9 original scripts and new audit script |
| `node --check public/app.js` | Passed, Node 22.16.0 |
| `bash -n install.sh migrate.sh` | Passed |
| `git diff --check` | Passed |
| Compare original migration bytes 001–007 | Passed |
| `python tests/integration/browser_audit.py` | Blocked: Chromium ERR_BLOCKED_BY_ADMINISTRATOR on local fixture URL |
| MySQL/Percona database integration | Not run: no server or PDO MySQL driver in environment |
| Live tado and production deployment | Not run, intentionally |

Audit unit cases cover authenticated origins, spoofed/invalid IP headers, role
policy, setting normalization, sensor-only changes, missing/offline state,
external classification, exact unique command matching, mismatched/failed or
ambiguous commands, reused command IDs, correlation window and invalid filters.
These are pure logic tests, not a substitute for database or endpoint tests.

## Required next tests (isolated environment)

1. Create a new empty **disposable** MySQL/Percona database with a name beginning
   `climate_gateway_test_`. Set `CLIMATE_TEST_DSN` (mysql DSN),
   `CLIMATE_TEST_USER`, and `CLIMATE_TEST_PASSWORD` securely in the test process;
   run `php tests/integration/audit.php` from the repository root. The script
   refuses a nonempty database or a database without the test prefix. It creates
   synthetic data, applies 008 twice, checks legacy row contents, observation
   deduplication, correlation, home/tenant scope, device associations, tolerance
   records, filtering and pagination. It leaves the disposable data for inspection.
   Do not use production credentials or a production host.
2. With Python Playwright and Chromium installed, run
   `python tests/integration/browser_audit.py` from the root on a machine that
   permits a local loopback fixture server. This exercises actual WebApp JS
   against mock API responses (not backend authorization). Verify desktop and
   mobile behavior visually, both themes, login persistence, trend and control
   regressions. The fixture browser launch was blocked in the build environment.
3. On an isolated application instance, exercise actual API authentication and
   role/tenant isolation; verify errors, request origin enforcement, migration
   compatibility, monitoring continuity and rollback with an existing data copy.
4. Validate historical TIR recalculation/coverage with representative historical
   data. Perform real-provider tests only with operator approval: no automated
   test here sends any live control commands.

## Decisions and limitations

- Audit reads are restricted to admin/operator, regardless of UI preference;
  the WebApp exposes audit in advanced mode only. Existing authorization model
  is tenant-based; there is no finer per-home user assignment schema.
- Peer IP only (REMOTE_ADDR); no forwarded-header trust configuration added.
  Review access, retention and IP privacy before production rollout.
- Audit starts after installation; old command/tolerance history remains in its
  original tables, not backfilled with invented attribution. A monitoring change
  is a separate observation linked to a command ID when evidence is unique.
- Polling cannot establish the external actor, app, thermostat or schedule;
  settings detected are heating power, target and overlay termination type.
  Timer-only duration changes and physical equipment verification are not inferred.
- Room-to-device associations use provider zone membership at event time; no
  fabricated device sensor values or attribution. Entity tabs require the entity
  to be present in current inventory. Global history remains available.
- Global filtering by period, action, origin and outcome plus cursor pagination;
  entity scope in room/device tabs and API. No CSV export or automatic retention.
- No new configuration or timer changes; migration is required before activating
  the candidate. Existing upgrade utility is separate and was not supplied or tested.

Status: **development candidate, not acceptance-tested**. Do not treat the
archive as a production-validated release. The database and browser acceptance
checks above remain open.

## Migration correction validation

All 10 top-level PHP regression scripts passed again, along with PHP lint,
JavaScript syntax and shell syntax checks. Six simulated database scenarios
passed: missing audit tables in check/status/dry-run/upgrade modes, already
complete schema, and missing legacy table (no DDL executed). These simulations
exercise migration control flow, not MySQL itself. Live MySQL validation remains
pending; this environment lacks pdo_mysql and a configured database. The external
climate-gateway-upgrade utility was not supplied, so its integration remains
unverified. Explicit --upgrade requires CREATE privileges; other modes are read-only.
