# Climate Gateway 0.5.21-dev test report

Built from the supplied 0.5.20-dev release. Includes migration 012 and upgrade revision 22.

## Verified in this environment
- PHP syntax checks for application and tests.
- All 18 PHP unit scripts passed, including new prediction settings, demand, stale/OFF handling, configurable history and future timestamp tests.
- Both existing JavaScript regression scripts passed (synthetic DOM/API).
- JavaScript, Python HAP service and upgrade Bash syntax passed.

## Not verified
- Live MySQL migration, inserts, readback, database grants, actual web browser rendering and live Tado/HAP communication. PDO MySQL is not installed in this container. No live heating control performed.
- Historical chart comparison must accumulate new records. Four-hour forecasts cannot be retrospectively reconstructed honestly.
- History is recorded on fresh successful Cloud refresh, not on every HAP cycle. No local-only history or full hybrid demand calculation. HAP-preferred readings can contribute to current deficit demand with existing Cloud zone state, but are not combined with Cloud regression history.
- Historical future demand is a conditional deficit estimate, not a full simulation of the anticipatory algorithm. Actual demand remains advisory. No confidence classification or automated retention policy in this release.
- Lightweight inventory without forecast=true uses current deficit only. Zone forecast endpoints include anticipatory calculation when a valid forecast exists.

See docs/UPGRADE-0.5.21.md for the migration procedure and semantics.
