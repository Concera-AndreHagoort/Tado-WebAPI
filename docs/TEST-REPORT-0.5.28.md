# Climate Gateway 0.5.28-dev — test report

Build base: the supplied v0.5.26-dev archive. No standalone v0.5.27 artifact was available. This is a development preview, not production certification.

## Executed tests

- 55 PHP file syntax checks (including integration test PHP files); 21 top-level PHP suites passed with PHP 8.4.24.
- 3 JavaScript fixture suites passed, including existing frontend refresh, sensor and PWA policy tests; Node syntax passed for app.js. Bash syntax passed for install.sh, migrate.sh and revision 28.
- New topology pure-PHP tests: duplicate Cloud/HAP serials, stable repeat import, grouping imported homes as floors, room/zone and installation relationships, inherited sources, fresh local preference and fallback, source quantity validation, missing channel/entity rejection, removal guards, independent unavailable native observations and rejecting destructive empty Cloud responses.
- Real Chromium with simulated API responses: topology creation/import/edit/assignment and empty-inventory explanation at desktop (1280px) and mobile (390px) widths. No page errors or horizontal overflow in tested view. Desktop screenshot reviewed. Account and measurement browser fixtures passed for admin and non-admin roles. These are not database or mobile device tests.
- Full loopback PWA browser fixture attempted; blocked before navigation by Chromium environment policy (`ERR_BLOCKED_BY_ADMINISTRATOR`). No Android installation claims. JS PWA policy tests still passed.
- Revision 28 migration-routing fixture passed for 012–015. Local source publication allowlist fixture passed, including topology source/migration/private tool; no GitHub publication attempted.
- Release archive and SHA256 verified locally after packaging.

## Outstanding tests / known limitations

- MySQL client, PDO MySQL and PHP cURL are unavailable in this build environment. No live migration, database transaction/concurrency, tenant isolation or actual HTTP session validation against Percona was performed. SQL DDL and migrations inspected, not executed. Fresh Debian 12 and 13 install tests remain outstanding.
- Tado returned empty inventory before this release. Guard protects a populated cache against a subsequent entirely empty home list or empty previously populated zone/device list, but cannot restore an already empty cache or establish why Tado omitted a home. Historical import is configuration-only and must be reviewed; no stale values are reintroduced to control routes. Partial membership loss is not automatically reconciled. HAP snapshots were tested with fixtures, not the live bridges.
- Current Dashboard/Devices still rely on legacy inventory; new Topology is an admin-only view. Native Tado/HAP observations are advisory and separate from generic measurement resolution. Shelly, Open-Meteo, P1 adapters, energy attribution and control algorithms remain future releases. No physical control enabled.
- Real password login, password recovery, remembered login, Android/iOS PWA installation, biometric/passkey authentication and CoCoS client regression remain outstanding. Existing v0.5.26 tools and installation documentation retained.
