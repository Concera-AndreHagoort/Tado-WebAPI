# 0.5.18-dev validation

- 43 PHP files passed syntax checking before the final config/guard edits; both edited PHP files were rechecked.
- All 16 PHP unit scripts passed, including new HAP merge tests for opt-in, stale, duplicate and newer-cloud cases.
- Two JavaScript integration fixtures passed; app.js passed syntax checking.
- Python service compiled; upgrade revision 21 passed Bash syntax checking.
- Existing simulated browser HAP discovery, failed pairing retry, successful pairing/read and scoped management passed on desktop dark/light and mobile. Main-page browser fixtures also passed in those layouts. New removal/reconciliation calls have not been tested against a real database or HAP service.
- User's diagnostic sample verified eight recognized and matched thermostats out of nine original accessories, including the bridge. The sample is not included in the release.
- No MySQL server/PDO MySQL driver or live HAP devices are available in this environment. Migration 011, alias reassignment, service restart and upgrade need target-server validation. Connected HAP removal/unpairing is not implemented; empty records only. Default Cloud values remain unchanged; HAP preference is opt-in. Hybrid budget and HAP control remain pending.
