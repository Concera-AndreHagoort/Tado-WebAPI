# 0.5.2-dev validation

Baseline: SHA256-verified 0.5.1-dev archive.

- 11 PHP regression scripts passed, including tenth-degree setpoint validation and rejection of invalid precision, range and types.
- 30 PHP syntax checks passed. Two JavaScript suites passed, including synthetic DOM tests of typing, debouncing, plus/minus and cancellation. JavaScript and Bash syntax checks passed.
- Migrations 001–009 unchanged.
- No browser, live provider, or MySQL integration tests performed. Actual Tado hardware may reject or round tenth-degree values; existing verification remains in place.
- Audit markers in Trend deferred, not removed from roadmap.
