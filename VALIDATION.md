# Validation - Climate Gateway v0.5.42-dev

Baseline v0.5.41-dev archive SHA256: 62637327cd6dc5709dce29d7e03a48ca5568ddef81148946f09492f80b7de518. Additive schema 019. Existing deployment/launcher protocol 1.

## Executed tests

- 30 PHP unit suites passed. New tests cover JSON Pointer escaping, numeric transformation and status mapping, source timestamps, future/actual separation, forecast array alignment, UTF-8 XML repeated elements/attributes, DTD rejection, restricted IP destinations, noncanonical URLs, POST acknowledgement, invalid headers and secret redaction.
- 39 runtime PHP syntax checks passed using PHP 8.4 CLI; application JS syntax and Python XML/HAP service compilation passed.
- Six JavaScript fixture suites passed, including no-native-dialog policy, local discovery, frontend refresh and PWA policy.
- New Chromium fixture passed in light mode at 1280px and dark mode at 390px. It exercises Generic HTTP setup/test/mapping/save with simulated API responses, provider account grouping, collapse/restoration using a storage fixture, type filtering, search, locally served thumbnails, and cached raw response source/text/tree views.
- Existing browser regression fixtures passed for main pages (light/dark desktop, dark mobile), HAP-only inventory (11 distinct devices across provider groups), HAP Connections, new provider setup/unpair warning, topology drag/drop, Dashboard collapse and application dialogs. Two old assertions were adjusted for provider grouping and the v0.5.41 HomeKit discovery wording; the original device counts and read-only checks remain.
- 57 deployment tests: 55 passed, 2 skipped. All 27 launcher/publication tests passed.

## Limitations and release acceptance

No live PHP cURL extension in this build runtime; network transport was not executed, although PHP transport syntax and security/response parser fixtures passed. Browser HTTP responses were simulated, not hardware or public weather API responses. No live MySQL/Percona migration or PHP 8.2/FPM activation, actual local hardware, remote pairing, GitHub push or production deployment. Actual browser storage persistence is still to be verified on beta; localStorage in tests is simulated. Product thumbnails are original schematic illustrations, not manufacturer photographs. Raw response sanitization is best-effort and only administrators can retrieve cached responses. XML is normalized rather than byte-exact. Arbitrary text time-series, custom unit storage, full JSONPath/XPath, automatically applying semantic roles to topology-based analytics, and using weather forecasts in heating predictions are not included. Public IPv4 is supported, private RFC1918 endpoints require explicit server-side allowlisting, HTTPS is required for credentials/custom headers, and POST requires confirmation. Forecasts are separate latest snapshots rather than historical measurements. Manual HAP accessory matching and other v0.5.41 limitations are unchanged.
