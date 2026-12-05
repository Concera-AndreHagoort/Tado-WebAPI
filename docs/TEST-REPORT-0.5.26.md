# Climate Gateway 0.5.26-dev — test report

## Passed in the build environment

- 53 PHP source/test syntax checks; 20 top-level PHP suites passed, including user account, passkey policy, session policy, provider and measurement tests.
- Three JavaScript fixture suites passed (frontend refresh, sensor readings, PWA policy). PWA tests include icon dimensions, network-only worker and exclusion of authenticated API requests, install prompt and fallback diagnostics, simulated registration failure.
- JavaScript syntax for app.js, pwa.js and sw.js; Bash syntax for install.sh, migrate.sh and host-specific upgrade revision 27.
- Reset CLI help and non-interactive/argument rejection; no password or database access on the negative tests. Existing password policy fixtures passed. Actual recovery transaction was not executed against a live database.
- Revision 27 source publication fixture includes the pinned Composer manifest, public manual, private tools; migration gate recognizes 012–014 for 0.5.26. No remote publication was attempted.
- Existing migration files unchanged (001–014); no migration added. Private recovery and initialization tools are outside public. Versioned installation manual rendered to HTML with local CSS.

## Outstanding / not accepted

The build environment has no mysql client, PDO MySQL driver or cURL PHP extension. Full `install.sh --check` stops at Missing mysql; the independent syntax and unit/fixture checks above were run separately. No fresh Debian 12/13 VM installation, MariaDB compatibility test, real DB migration or password recovery test, real Apache/PHP-FPM deployment, live CoCoS bearer integration, Android/iOS PWA installation, persistent browser login or real passkey registration/sign-in was performed. The user reports Android installation still unsuccessful and has not been able to test email/password login; the previous manual password recovery attempt was rejected by the minimum length policy and used a role label rather than the numeric user ID. These are open acceptance items. The certificate and hostname were independently verified by the user's server, not by this build.

The PWA diagnostics expose browser capability and worker registration status without weakening HTTPS, cookie or CSRF requirements. The reset CLI retries invalid passwords and lists accounts by numbered selection. Do not treat either as proof of successful real-device installation or live authentication. Optional HAP/Composer dependency installs require network access and real environment validation. The installer targets Debian 12/13 and is a development preview, not production-certified. Existing installations must use their controlled upgrader instead of the fresh installer.
