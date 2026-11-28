# 0.4.5-dev validation

Baseline: delivered v0.4.4-dev TAR.GZ, SHA256 verified before extraction. GitHub was not modified. No production access or actual provider commands.

Passed:
- `for t in tests/*.php; do php "$t"; done` (10 scripts, all exit zero; includes multiple named regression groups and new command translation, inventory projection, unchanged-temperature, and offline/missing/future timestamp assertions).
- `node tests/integration/frontend_refresh.js` and `node tests/integration/sensor_readings.js` (synthetic API/DOM; includes encoded public zone command refresh, long unchanged values, zero/missing values, offline indicator, API Explorer path validation).
- `node --check public/app.js`.
- `find src public bin tests -name '*.php' -print0 | xargs -0 -n 1 php -l` (26 files).
- `bash -n install.sh` and `bash -n migrate.sh`.
- All migration files 001–008 match the v0.4.4 baseline.

Not verified:
- `python tests/integration/browser_audit.py`: attempted, Chromium navigation blocked with `net::ERR_BLOCKED_BY_ADMINISTRATOR` on the local fixture URL. The browser fixture now includes hours-old sensor readings.
- Actual database/HTTP integration and full installer preflight: no PDO database drivers, MySQL server or PHP curl extension in this environment. The route tests validate projection and command translation, not live authenticated HTTP/DB behavior. Real authorization, provider operations, migration check and deployment must be tested on an isolated installation.
- No live Tado control commands sent. No production deployment or GitHub publication performed.

Behavioral decisions: historical calculations no longer exclude values solely because a measurement timestamp is over 15 minutes old; successful consecutive online observations are still required. Missing/future timestamps and monitoring gaps remain excluded. UI renders available cached values without a timestamp, but does not recover omitted readings from historical storage. No per-device temperature is inferred from a zone. Simulator public routes are replaced; old numeric identifiers are intentionally incompatible. Setpoint commands default to next-schedule override, and manual/heat mode requires explicit temperature. Existing control route and physical control policy remain unchanged.
