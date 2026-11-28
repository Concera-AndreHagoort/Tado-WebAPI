# Coding standards

Target PSR-12 and PHPDoc for PHP, JSDoc for JavaScript, four-space indentation, meaningful names, explicit types and parameterized SQL. Document public contracts, exceptions, units, side effects and security boundaries. Keep secrets outside the web root. Avoid comments that merely restate code. Existing migrations are immutable; add new migrations rather than reformatting old ones.

This release improves formatting and method documentation but does not certify PSR-12 compliance. Some long expressions and compact variable names remain. PSR-4 autoloading, PHPStan, PHP_CodeSniffer, PHPUnit, ESLint and ShellCheck are future development tooling; they are not installed by the runtime installer.
