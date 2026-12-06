# 0.5.14-dev experimental commissioning validation

Baseline: v0.5.13-dev archive and upgrade revision 17. This is a partial development milestone, not the complete agreed hybrid provider implementation.

Passed in the development container: 20 PHP source lint checks; all 15 existing PHP test files; both existing JavaScript regression files; app.js syntax; Python bytecode compilation of the HAP service; Bash syntax of revision 18 and optional installer. The Controller calls were checked against the upstream aiohomekit 3.2.20 source. No HAP runtime, real pairing, real service installation, browser end-to-end HAP flow, live MySQL or upgrade execution was tested. No new database schema required from 0.5.13. Existing tests do not validate the new HAP workflows.

Implemented: optional integrated service, account-scoped admin discovery/pairing/accessory read, local-only test account creation, persistent pairings, disabled-provider warning filtering, optional upgrade installation via --with-hap. No HAP writes.

Not implemented: automated HAP monitoring and mapping, merged universal API measurements, hybrid/fallback/only strategies, cloud quota adaptation, independent health integration or removal of pairing through UI. Do not use this release as a local heating data source. Pairing may change bridge authorization state, which application rollback alone cannot undo.
