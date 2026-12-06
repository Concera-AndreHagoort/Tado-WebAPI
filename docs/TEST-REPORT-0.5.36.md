# Climate Gateway 0.5.36-dev - validation

Based on the full v0.5.35-dev archive, verified SHA256 403b05c316dae943297a8fe46c74641b2e7c79a3151784dc7cf6edf24747347d. No database schema or launcher changes.

## Current release checks

- All 27 PHP unit suites passed. PHP syntax check of the modified API endpoint and JavaScript syntax check passed.
- All five existing JavaScript fixture suites passed.
- New Chromium Dashboard collapse fixture passed at 1280px in light and dark mode and 390px in dark mode. Checked default expansion, independent collapsing, zone counts, refresh retention, preference restoration after simulated account reinitialization, renamed and newly added groups, environment and user separation, keyboard operation, invalid stored JSON, storage write failure, viewport width and no modifying API calls.
- Existing main-page Chromium design fixture passed in light and dark desktop and dark mobile layouts, covering Dashboard, Devices, Providers, Audit and API Explorer.

## Decisions and limitations

The existing Dashboard uses provider homes as groups (including the current floor-like homes). It is not converted to the independent physical topology in this release. Collapsing affects presentation only; summaries and monitoring are unchanged. Provider warnings remain visible. Collapsed IDs are stored locally under a per-environment/per-user key. The preferences API adds an authenticated user_id field to establish that scope; no credentials are stored. No cross-browser synchronization. If localStorage is unavailable, the in-memory state works until sign-out/reload. Browser fixture used simulated localStorage and API data; actual navigation was blocked by the environment policy. Browser restart persistence, live deployment, MySQL and real provider communication were not tested. No GitHub push or production change was performed. Previous HAP pairing issue remains unresolved.
