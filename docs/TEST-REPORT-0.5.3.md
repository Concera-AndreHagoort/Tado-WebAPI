# 0.5.3-dev validation

- Baseline 0.5.2-dev archive SHA256 verified before extraction.
- All 12 PHP regression scripts (including forecast) and both existing JavaScript suites passed. PHP lint: 31 files. JS and shell syntax passed.
- Real Chromium in-memory document fixture passed: 460px control width, compact height, input inside dial, direct entry, +0.1 adjustment, four-hour forecast value and legend toggle. Screenshot uses actual HTML, CSS and JS with simulated data. Full HTTP browser acceptance remains blocked by Chromium administrator policy (localhost navigation); production CSP, real provider requests and live MySQL integration were not exercised.
- Forecast tests cover warming, constant values with old sensor timestamps, insufficient history, stale/offline/retained readings, observation gaps and power/setpoint changes. Predictions are conditional linear extrapolations; no empirical accuracy validation or future schedule/weather modelling. No schema changes.
- Live acceptance remains required; shared-home live deduplication remains untested.
