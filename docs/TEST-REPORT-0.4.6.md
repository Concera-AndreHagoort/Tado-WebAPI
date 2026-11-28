# 0.4.6-dev validation

Baseline: supplied v0.4.5-dev archive, SHA256 verified. No production access or provider writes. GitHub was not changed.

Passed: all 10 `tests/*.php` scripts (including retention isolation, zero reading, recovery, and retained-temperature KPI assertions); `node tests/integration/frontend_refresh.js`; `node tests/integration/sensor_readings.js` (including retained display and audit grouping); `node --check public/app.js`; PHP lint of 26 files; `bash -n install.sh` and `bash -n migrate.sh`.

Not tested: live browser acceptance, MySQL integration, actual provider responses, quota exhaustion/429 persistence and recovery with real database, unattended deployment and GitHub publication. PHP environment has PDO but no database driver or curl. Provider response validation and rate-limit changes require integration testing. Network failures preserve the old cache; automatic retries and general transient-error backoff are not introduced. Retained readings are limited to the previous provider cache, not historical storage. External configuration form refresh and comprehensive normal/advanced error presentation remain open. See upgrade notes for implementation decisions.
