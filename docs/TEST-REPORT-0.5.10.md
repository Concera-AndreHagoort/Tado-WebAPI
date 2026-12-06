# Climate Gateway 0.5.10-dev validation

Baseline: SHA256-verified 0.5.9-dev release archive. PHP 8.4.24 CLI: all 12 standalone PHP regression scripts and 32 PHP syntax checks passed. Both Node regression suites, app.js syntax and both shell syntax checks passed.

Forecast tests verify the four hourly percentages, unchanged temperature predictions, method metadata, saturation, target boundary, preservation of measured demand, fresh OFF with and without history, stale/offline/retained observations, missing target, insufficient history and out-of-range predictions. Existing API routes already share Forecast::forHome; no routing or authentication logic changed. No additional provider calls or database queries. CSS, JavaScript and migrations unchanged; HTML version strings only.

Not tested: live Apache/PHP-FPM endpoint, MySQL integration, live Tado hardware, PHP 8.2 runtime, or empirical forecast accuracy. The 2 C proportional band is an uncalibrated design assumption, not a prediction of actual provider demand. No deployment or GitHub publication performed.
