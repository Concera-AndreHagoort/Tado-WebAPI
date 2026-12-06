# Validation - Climate Gateway v0.5.39-dev

Baseline v0.5.38-dev archive verified (SHA256 ca46088fbe782b5c900717d68e37cb25f31a0bbda54d360dc3f69e9fbdf2b393). Schema revision remains 016 and launcher protocol 1.

- PHP regression suite: all 27 test files passed.
- JavaScript regression suite: all six fixture suites passed, including no-native-dialog policy.
- Deployment unit tests: 57 executed, 55 passed, 2 skipped. The new tests exercise target-only repair, no unnecessary restarts, failed HAP socket retry, isolated runtime provisioning and preservation of old runtime and pairing state on failure.
- Launcher/publication tests: 27 passed.
- Chromium provider sync budget fixtures: passed in light and dark mode.
- Chromium provider spacing fixture: passed collapsed and expanded in both themes at 1280 and 390 px, checking 16 px toolbar-to-card distance, 12 px action gap, 16 px action padding and no horizontal overflow. Initial fixture lacked a visible administrator button; after correcting fixture setup, all four cases passed. No application changes were needed for this fixture correction.
- Real PHP CLI socket protocol probe as www-data: passed against a simulated local Unix socket.

Limitations: no live systemd, MySQL, PHP-FPM, package-download provisioning or physical HAP bridge tests performed on the user's server. The existing server infrastructure is required. HAP additional controller enrollment/revocation is not included; no existing pairings are modified. The browser fixtures use simulated provider responses. A healthy existing shared Python runtime may be reused without modification; if a new runtime is required it is created under the target environment.
