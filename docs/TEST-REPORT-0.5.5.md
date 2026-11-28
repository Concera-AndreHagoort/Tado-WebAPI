# Climate Gateway 0.5.5-dev validation

Baseline: v0.5.4-dev release archive, SHA256 verified. Scope: main-page design only; no new migrations or API contract changes. Existing detail popup HTML and CSS rules are retained; the shared Audit renderer now also supports global context.

Passed:
- All 12 standalone PHP regression scripts; 31 PHP files under src, public, bin and tests syntax-checked; shell and JavaScript syntax checks.
- Both existing Node.js regression suites (including control, sensor retention, provider visibility, API paths and audit grouping).
- Actual Chromium rendering and interaction fixtures for all five main pages at 1280px dark and light, and 390px dark. Includes room/device counts, account-specific refresh, shared-home preference consistency, audit expansion and home filter, API request and parseable copied JSON text.
- Existing five detail tab fixture at the same three viewport/theme combinations and separate compact thermostat/forecast fixture.
- Migrations directory unchanged compared with v0.5.4-dev.

Limitations:
- All Chromium interactions used deterministic simulated responses, not live hardware/database. HTTP browser integration was attempted but blocked by Chromium's ERR_BLOCKED_BY_ADMINISTRATOR policy for loopback navigation. Live provider authorization, write effects, DB persistence and shared-home deduplication remain acceptance tasks.
- The existing inventory API does not supply room names for devices; device cards show serial/type and connection/battery, with room displayed only if provided. Existing provider quota/authorization/force discovery controls remain in the expandable management panel; refresh and disconnect are directly accessible per account. Provider quota status is fetched from local API endpoints, not Tado cloud calls. Existing provider removal behavior is unchanged (disconnect, not delete).
- Responsive layouts use the existing mobile menu and stack cards when necessary. Screenshots are real Chromium fixture renders, not production screenshots.
- Upgrade revision 13 is supplied separately: its Bash syntax and isolated publication source-copy allowlist were verified. Revision 12 rejects browser_design.py and browser_pages.py during GitHub publication. No deployment or GitHub push was performed.
