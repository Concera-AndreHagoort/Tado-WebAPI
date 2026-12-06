# Climate Gateway 0.5.32-dev — validation

Baseline: original v0.5.31-dev full ZIP, SHA256 `608be45cdcd811e14215c8103bf61004264f8e50f2a088e55be3e957aaebcdfb`. Schema revision stays 016. Earlier Percona reset records in the package are historical, not tests of this release.

## Passed

- 36 runtime PHP syntax checks on PHP 8.4.24; 27 PHP unit suites, including bridge-only floor assignment, moving/unassigning a bridge with no current discovery, preserving bridge identity on floor duplication, rejection of a renamed ordinary device, provider paths from Cloud and HAP and retention of multiple provider room memberships.
- 5 JavaScript fixture suites and app.js syntax check.
- Chromium topology fixture: desktop 1280px light and mobile 390px dark; drag and drop, room moves, device assignment, duplication, filtering, mobile picker, no horizontal overflow.
- New Chromium pointer drag fixture: 1440px in light and dark mode; actual mouse movement from right-hand device grip to home, from unassigned tree grip to room, from assigned tree grip to another room, Internet Bridge to floor, rejected ordinary device to floor, floor editor and unassign, home-before-unassigned tree order, full provider path, computed style parity across Devices and Topology, no JavaScript errors.
- 50 deployment tests executed (48 passed, 2 skipped), with PHP helpers enabled; 25 launcher tests and 2 publication staging/opt-in tests. These verify source staging and retention of the repository LICENSE, not real SSH/GitHub access.

## Not verified here

The user's specific v0.5.31 live drag failure was reported but not independently reproduced on their browser/server. Pointer handling was rewritten to avoid native draggable/button/SVG event ambiguity; the new desktop mouse fixtures pass against the actual pure PHP topology model and shipped frontend. Actual touchscreen dragging, real Apache/PHP 8.2 FPM, MySQL transactions and live Tado/HAP observations require beta acceptance. The ordinary deployment hook and database schema are unchanged; no live schema/credential reset was performed. No GitHub push was attempted. The optional launcher must be installed and configured on the host before automatic publication can work. Unknown device models remain labelled with the reported type or Unknown device; no fabricated provider location is added. No Dashboard rewrite or new provider adapters included.
