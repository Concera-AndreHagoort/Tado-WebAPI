# Climate Gateway 0.5.19-dev test report

Baseline: 0.5.18-dev release archive. Focus: provider removal only. No schema, HAP service, monitoring, control, or inventory changes. Upgrade revision 21 remains suitable for an already migrated 0.5.18 installation.

The previous removal gate treated any cached JSON or pending authorization payload as active usage, regardless of expiry. The DELETE predicate also required SQL NULL values for both credential columns. The revised gate allows disconnected Cloud providers with cached data and expired pending authorization, while retaining the reserved account, stored Cloud credentials, active pending authorization, persisted HAP identity and service-side pairing checks. The SQL DELETE rechecks these conditions and verifies that one row was removed. Active pending authorization can be cancelled through Manage. Cached provider data is removed with the row; separate history and audit tables are untouched. HAP service unavailability continues to block removal when HAP is installed. The actual stored fields on the affected server have not been inspected.

Validation in the build container:
- PHP syntax: 44 files passed.
- All 17 top-level PHP test scripts passed, including 12 new removal policy cases.
- Both existing JavaScript regression scripts passed (synthetic DOM/API).
- Application JavaScript syntax passed.
- Real MySQL DELETE execution and browser/server end-to-end removal not tested; PHP has no MySQL PDO driver in this container.
- Live HAP pairings not tested or changed.

On the server, upgrade from 0.5.18, refresh the browser, expand the obsolete disconnected Cloud entry, and select Remove. Verify both Local HAP entries and both existing Cloud accounts remain unchanged (except the removed obsolete entry). If refused, the new reason should identify the blocker.
