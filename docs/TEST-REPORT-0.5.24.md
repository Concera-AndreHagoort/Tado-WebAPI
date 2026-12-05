# Climate Gateway 0.5.24-dev - validation

Built from the supplied v0.5.23-dev archive (SHA256 verified). Scope: provider-neutral external channel registration, assignment, sample storage, freshness/priority resolution, additive API projection and administration UI. Existing thermostat control, monitoring, predictions and credentials were not modified. No physical Shelly or OpenTherm integration.

Passed in the build environment:
- PHP syntax: 51 files; 20 PHP unit suites, including new measurement registration, role compatibility, numeric/time validation, fresh-source priority, native fallback, ties, stale/retained/disabled data and room isolation.
- JavaScript syntax, frontend_refresh and sensor_readings regression suites.
- Browser measurement fixtures using mocked API responses: desktop dark, mobile light, non-admin visibility. Tested assignment submission, new channel registration, room detail and horizontal overflow. Verified requested themes.
- Existing account UI fixtures (admin, operator, viewer), using mocked API responses.
- Upgrade revision 24 shell syntax.

Limitations:
- No PDO MySQL driver or MySQL/Percona server available. Migration 014, actual sample transactions, schema grants, tenant authorization with real sessions and live API requests are not integration-tested. Validate on staging before deployment.
- No live Shelly polling, BLE, MQTT, floor control, weather, energy or OpenTherm commands. New measurements do not affect legacy heating fields or predictions.
- Each channel has one room/function assignment at a time; room IDs still come from Tado. No channel deletion/rename, dedicated ingestion credentials, assignment audit, history retention or additional trend rendering yet. GET sample history limited to 2,000 observations in the last 24 hours. Do not ingest high-frequency streams yet.
- The prior release's passkey dependency and live authentication limitations remain. The previously noted graph/audit browser fixture issues were not retested in this iteration.
