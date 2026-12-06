# Coding standards

Target PSR-12 and PHPDoc for PHP, JSDoc for JavaScript, four-space indentation, meaningful names, explicit types and parameterized SQL. Document public contracts, exceptions, units, side effects and security boundaries. Keep secrets outside the web root. Avoid comments that merely restate code. Existing migrations are immutable; add new migrations rather than reformatting old ones.

This release improves formatting and method documentation but does not certify PSR-12 compliance. Some long expressions and compact variable names remain. PSR-4 autoloading, PHPStan, PHP_CodeSniffer, PHPUnit, ESLint and ShellCheck are future development tooling; they are not installed by the runtime installer.

## Release acceptance requirements (from 0.5.26)

Keep stable `docs/INSTALL.md` and `public/INSTALL.html` current when dependencies, configuration, migration requirements or CLI tools change. Use one changelog and automatically generated validation report; permanent rules are in the release root `AGENTS.md`. Keep private tools under `bin/tools/`, never under `public/`; maintain interactive root-only administrator recovery. Never claim real-device authentication, PWA, or fresh-install support based solely on mocked tests. Report outstanding integration and acceptance tests explicitly.

## Provider integration safety

Generic HTTP requests must validate/pin destinations, disable redirects/proxies, verify TLS, bound responses and retain encrypted configuration. Require explicit acknowledgement for repeated POST requests. Never execute arbitrary user-supplied mapping code. Keep forecast data separate from actual measurements; scope raw response access to administrators and redact known secrets.
