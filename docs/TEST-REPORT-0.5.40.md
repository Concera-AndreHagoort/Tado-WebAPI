# Validation - Climate Gateway v0.5.40-dev

Baseline v0.5.39-dev ZIP verified against SHA256 42926995eab971ef0b6b5d613264b4e2caa75af53f4140aa7143021d455bba82. Additive migration 017; existing deployment launcher protocol 1.

## Executed tests

- 28 PHP unit test files passed, including new DSMR CRC, units, gas timestamps, rejection of non-gas M-Bus measurements, Shelly placeholder rejection, identity and LAN validation.
- 37 runtime PHP files passed syntax checks. Application JavaScript syntax and Python AST checks passed.
- Six JavaScript fixture suites passed, including no-native-dialog policy and revised HAP tile expectation (no physical paths).
- HAP pairing-management mock tests passed: independent keys, approval, last-administrator detection, acknowledgement, failure preservation and selective removal.
- Chromium HAP discovery/PIN setup/read fixtures passed in light and dark desktop and dark mobile layouts. HAP-only inventory fixture passed at desktop/mobile with 11 unique devices.
- Chromium action-dialog fixtures passed in both themes and desktop/mobile. New provider registration and HAP risk confirmation fixture passed at light 1280px and dark 390px, using simulated provider HTTP responses.
- Real PHP WebSocket collector passed against a local simulated server with handshake and fragmented DSMR telegram, including gas counter. No physical Homey meter was used.
- Deployment tests: 57 executed, 55 passed, 2 skipped. Launcher/publication tests: 27 passed.

## Limitations and remaining acceptance checks

No live MySQL/Percona migration or PHP 8.2/FPM activation was tested. PHP runtime here lacks cURL and PDO MySQL; Shelly transport and persistence require live validation. No real HAP bridge, pinned aiohomekit runtime or firmware interoperability test was performed; pairing management was tested with mocks. Check enrollment, list/remove semantics and concurrent connections on suitable test hardware. Removing the last administrator can erase ALL pairings. Never reset a working production bridge to test beta.

Homey uses periodic WebSocket sampling (minimum 60 seconds), not a persistent stream. Device capabilities depend on firmware and exposed RPC data; XL external temperature/humidity sensors are not guaranteed to appear. Local provider inventory and topology are admin browser views. Histories use existing measurement-channel API; automated heating/energy correlation, advanced charts, gas flow derivation and costs are deferred. The unpaired provider remains disabled and listed; a distinct Remove operation is not exposed. No production deployment or GitHub push performed. Existing configured publication behavior remains unchanged.
