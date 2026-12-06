# Climate Gateway v0.5.1-dev test report

Baseline: SHA256-verified v0.5.0-dev archive; user accepted all tested scenarios, shared-home live duplication not tested.

- 11 PHP unit/regression scripts, all passed (including provider membership and deduplication).
- 2 JavaScript suites, passed, including new synthetic DOM provider visibility and shared-home preference tests.
- 29 PHP syntax checks, passed; JavaScript and Bash syntax checks passed; browser test Python compilation passed.
- Migrations 001–009 byte-identical to baseline.
- Browser test attempted; Chromium navigation blocked by administrator policy (ERR_BLOCKED_BY_ADMINISTRATOR).
- MySQL integration not run: PDO MySQL driver unavailable. New single-home preference integration cases included.
- No live Tado requests, deployment or GitHub publication performed.
- Live shared-home discovery and failover still require verification. Initial shared-home discovery may spend three extra API calls to establish account membership; normal duplicate refresh suppression remains.
- Scope: provider-scoped home visibility, preference synchronization and shared-home membership correction. Advanced quota detection, Retry-After and adaptive polling are deferred to a follow-up release.
