# Validation - Climate Gateway v0.5.43-dev

Baseline v0.5.42-dev archive SHA256: ac0e88ddd2853bdc9058fb9200bdd6d1559f4ca1b599517c97916664ad2f573c. Additive schema 020; deployment/launcher protocol 1.

## Executed tests

- 31 PHP unit suites passed, including device tile key validation, HTTP mapping identity, and local provider parsers. Local provider suite was rerun after optional Shelly configuration lookup was added.
- 40 runtime PHP syntax checks and JavaScript syntax checks passed. Migration runner and public API syntax were rechecked after version updates.
- Six JavaScript fixture suites passed.
- 57 deployment tests: 55 passed, 2 skipped. All 27 launcher/publication tests passed.
- New Chromium fixture passed in dark and light desktop (1280px) and dark mobile (390px). Verified room-level source labels, zero demand, P1 power/daily data, Shelly model artwork, solar irradiance, popup width consistency, custom ordering and simulated persistence request. Screenshots captured after version update.
- Regression browser fixtures passed for main pages, HTTP provider and raw data, HAP-only inventory, HAP Connections and Topology drag/drop in both themes.
- P1 TCP/WebSocket simulation executed the PHP polling reader: delayed fragmented checksum-valid telegram with ping (3.69s), separate second polling connection (0.17s), early peer closure (0.05s) and bounded read deadline (1.06s). The complete live monitor retry and scheduling path was not exercised against hardware.
- Migration definitions checked statically, including conditional failure-counter addition for existing installations and initial definition for fresh databases.

## Limitations and release acceptance

No live MySQL/Percona migration or PHP 8.2/FPM activation was performed. PHP cURL and PDO MySQL extensions were absent in the test runtime. No physical Homey/Shelly/Tado device or concurrent production/beta polling was tested. The browser data and persistence API were simulated. Actual database persistence, energy-counter baseline queries, firmware-specific thermostat target lookup, and production deployment remain unverified. Daily energy is an estimate based on available historical readings; missing baselines and counter resets suppress daily estimates. Product artwork is original locally bundled product-style SVG, not manufacturer photographs; model accuracy is approximate. Device tile settings are tenant-wide and available to administrators in a dedicated Device tile tab. Unknown devices retain fallback icons. Topology keeps the wider two-pane layout. Arbitrary free-text time series and forecast integration into heating predictions remain out of scope. Existing pairing and physical-control policies are unchanged.
