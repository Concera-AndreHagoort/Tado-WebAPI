# 0.4.3-dev validation

Baseline: supplied v0.4.2-dev archive, SHA256 verified against its supplied checksum. No live deployment or provider writes.

Passed: 26 PHP syntax checks (`find src public bin tests -name '*.php' -exec php -l {} \;`), all 11 top-level PHP regression scripts (`for t in tests/*.php; do php "$t"; done`), JavaScript syntax (`node --check public/app.js`), Bash syntax (`bash -n install.sh migrate.sh`), unchanged migration directory (`diff -qr`). Expanded control tests cover default enablement, legacy allowlist ignored, roles, unsupported/missing zone type and explicit/invalid disable flags. Tolerance tests cover rejecting device save/reset before database access and preserving historical tolerance resolution.

Not executed: MySQL integration (PDO MySQL unavailable), live provider operations (intentionally excluded), browser acceptance (not run), full deployment preflight. Verify on isolated test installation. GitHub publication not performed.
