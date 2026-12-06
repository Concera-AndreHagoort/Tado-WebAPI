# Validation - Climate Gateway v0.5.41-dev

Baseline v0.5.40-dev ZIP SHA256: 7d4fa5a9658c6544ce040d894c626ba286a6e99966ffb5cc252b00699884e003. Additive schema 018. Existing deployment protocol 1.

## Executed tests

- 29 PHP unit suites passed, including verified bridge identity, unique account and manufacturer matching, ambiguity rejection, standalone isolation, freshest verified observation and expiration/fallback tests.
- 38 runtime PHP files passed syntax checks. Application JavaScript syntax and HAP service Python compilation passed.
- Six JavaScript fixture suites passed, including no-native-dialog policy, frontend refresh, sensor readings and local discovery.
- Chromium HAP discovery/PIN setup/read passed at dark/light 1024px and dark 390px. HAP-only inventory fixture passed at 1280px and 390px with 11 distinct simulated accessories.
- New Connections browser fixture passed at light 1280px and dark 390px; verified explicit link request, opening and closing nested provider configuration, and integrated controls after a simulated successful link.
- New provider registration and mandatory HAP unpair acknowledgement browser fixtures passed at light 1280px and dark 390px.
- HAP pairing management mock tests passed (independent keys, approval, last-administrator detection, acknowledgement, failure preservation, selective removal).
- 57 deployment tests: 55 passed, 2 skipped. 27 launcher/publication tests passed.

## Limitations

No live MySQL/Percona migration, PHP 8.2/FPM activation, actual hardware or pinned aiohomekit firmware interoperability test. PHP 8.4 CLI used for local tests. No production deployment or GitHub push. Backend identity/fallback tested with fixtures, and UI linking tested with simulated API responses, not a physical bridge. Original schematic illustrations replace proposed official photos; device/menu variants must be checked on the actual hardware. Standalone HAP currently exposes recognized climate/battery characteristics only, not general accessory control. Existing unmatched legacy topology records are retained, but their new scoped device identities may require manual reassignment. Accessory-level manual mapping, detach/reclassify UI and full per-measurement persistence/fallback (beyond temperature/humidity in unambiguous zones) are deferred. Cloud-only data is not invented from HAP; do not confuse fresh local observations with live Cloud control. The generic HTTP provider is not part of this release.
