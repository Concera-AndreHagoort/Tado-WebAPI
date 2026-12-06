# Climate Gateway 0.5.23-dev - validation

Baseline: v0.5.22-dev release archive. Scope: battery capability display, HAP source presentation, account administration, admin-only advanced settings, optional WebAuthn integration, additive migration 013. No change to demand calculations or HAP source selection.

Passed locally:
- PHP syntax checks (49 PHP files), 19 PHP unit suites, including battery capability, account role and passkey input validation.
- JavaScript syntax, frontend_refresh and sensor_readings regression suites.
- Browser page fixtures (desktop dark/light and mobile dark), HAP fixtures (desktop dark/light and mobile dark).
- New browser_accounts fixture (admin desktop dark, operator mobile light, viewer desktop dark); simulated API data, not live authentication.
- Upgrade revision 23 shell syntax.

Limitations and failures:
- Existing browser_design graph-toggle assertion also fails on the unmodified v0.5.22 baseline.
- Browser audit fixture blocked by local Chromium navigation policy.
- No PDO database driver or live MySQL/Percona available for migration or full authentication integration testing.
- Composer dependency download blocked; actual WebAuthn signature verification and authenticator enrollment/sign-in not tested. Passkeys remain disabled by default; see PASSKEYS.md. Do not enable before staging validation.
- Fresh HAP source means recently observed by the gateway (five-minute window), not verified fresh RF measurement or simultaneous direct radio pairing.
- Existing API keys remain supported and are not rotated on password change. Disabled accounts lose API access; test existing integrations before production deployment.
