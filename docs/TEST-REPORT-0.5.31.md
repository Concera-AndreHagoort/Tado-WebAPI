# Climate Gateway 0.5.31-dev — validation

Baseline checksum: `c292b16f2386db9d8153fcd339367301978da53f49b6ed34edd90bdbe9d9366f` (v0.5.30-dev deployment revision 3, matching the successful user deployment).

## Passed in this build

- PHP 8.4.24 syntax: 36 runtime PHP files. 27 PHP unit suites, including new topology normalization, device assignment, move, order, duplication, import, provider override validation, quota scheduling and upstream rate-limit cases.
- Five Node.js fixture suites; JavaScript syntax checked.
- Chromium topology fixture using the actual PHP pure layout model: desktop 1280px light and mobile 390px dark; native desktop drag/drop, room move, device assignment, duplication, filtering, mobile picker, no horizontal overflow.
- Chromium synchronization-budget fixture: light and dark; 99.9%, 10%, 7.5%, 0% colour/label thresholds; saved budget and refresh interval request.
- Chromium local-device fixture: 11 deduplicated HAP accessories in desktop/mobile layouts, per-bridge source status and refresh/logout.
- Existing Chromium main pages, HAP pairing/read, accounts, measurement and design fixtures passed. All fixtures use simulated provider/network responses, not physical devices or live Tado authorization.
- 50 deployment tests (48 passed, 2 skipped) and 25 launcher tests (25 passed): 73 passed in total. The original revision-3 deploy/launcher hooks and reset safeguards are retained.

## Not verified here

No MySQL/Percona server or PDO MySQL extension is available in this execution environment. Migration 016 and transactional provider-settings/topology writes therefore need on-host verification. The migration is additive and the deploy hook takes a target-specific backup before DDL; do not deploy production until beta has passed. PHP 8.2/FPM, real Apache route activation, native mobile drag/drop, actual HAP observations and live upstream authorization are not tested here. Native drag/drop is tested on desktop; the mobile picker and room ordering buttons are available as alternatives. The existing loopback HTTP audit browser fixture was blocked by Chromium's administrator policy; unit audit tests passed. Prior v0.5.30 validation artifacts are historical, not evidence of live v0.5.31 tests.

The HAP monitor now reads configured bridges directly and logs counts/errors; this addresses the silent successful-run failure mode. It is not proof of the cause or resolution of the intermittent stale status on the actual bridge. The Cloud monitoring-paused status is a heartbeat/enablement hint, not an actual systemd state query. Provider discovery, Tado API usage, heating control and PWA behavior still require live checks. No new provider adapters or topology-based Dashboard/control rewrite are included.
