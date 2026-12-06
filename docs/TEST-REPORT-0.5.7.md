# Climate Gateway 0.5.7-dev validation

Baseline: SHA256-verified v0.5.6-dev archive. Implemented the approved 0–3 wave display on Dashboard and Control, additive zone demand fields and optional historical demand Trend. No additional provider calls, schema migration, or upgrade utility changes.

Passed:
- All 12 standalone PHP regression scripts, including demand boundaries, invalid/missing values, timestamps and online/offline trend observations.
- 32 PHP syntax checks, both Node regression suites, JavaScript syntax and both Bash syntax checks.
- Chromium simulated API fixtures: all five main pages and five popup tabs at 1280px dark/light and 390px dark. Dashboard one/two/three waves, unknown and 100% values; Control demand icon; Trend toggle and displayed demand checked.
- Visual inspection of dark Dashboard, Control and enabled demand Trend screenshots.
- Migration files unchanged.

Design choices: the optional Trend demand series is off by default, uses a step line, and shares a fixed 0–100% right axis with humidity when enabled. Raw provider demand is preserved for valid values (numeric strings normalized); missing/invalid values become null. Offline UI/history does not represent cached demand as live. The API retains valid last reported values with connectivity and timestamp context. Historical data is available only where demand was recorded; no fabricated backfill. Gateway thresholds are not verified against Tado's internal mapping.

Limitations: no live Tado hardware, live MySQL or full HTTP integration was tested. Live shared-home deduplication remains outstanding. No deployment or GitHub publication performed.
