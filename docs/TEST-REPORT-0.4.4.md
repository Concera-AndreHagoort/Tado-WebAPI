# 0.4.4-dev validation

Baseline: supplied v0.4.3-dev archive, checked against supplied SHA256. No live provider writes or deployment.

Passed: all 11 top-level PHP regression scripts (`for t in tests/*.php; do php "$t"; done`), 26 PHP lint checks, `node --check public/app.js`, `bash -n install.sh migrate.sh`, and `node tests/integration/frontend_refresh.js` (synthetic API/DOM tests for successful control/configuration/provider writes, read/session exclusions, failed write, refresh of selected entity and protection of pending edits).

Not executed: real browser acceptance, MySQL integration (PDO MySQL unavailable), live provider commands, server upgrade utility. No cross-client push is implemented. Existing local polling updates inventory and idle popup details; external configuration changes may need a local refresh or reopening the configuration tab. The provider duration field is optional and no timer-duration verification is added. No GitHub publication.
