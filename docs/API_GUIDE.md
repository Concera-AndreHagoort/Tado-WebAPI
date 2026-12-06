# API guide
All endpoints require an authenticated browser session or `Authorization: Bearer YOUR_KEY` (except the public WebApp). Success uses `data` and `meta`; errors use `application/problem+json`. GET `/api/v1/system/health` checks database access. Use curl --cacert with a private CA.

## Physical room heating control (0.5.45-dev)

Physical HOME / FLOOR / ROOM topology defines stable room IDs. Assign devices in Topology, then open a room on the Dashboard and configure sources and setpoint before enabling demand. No provider account is required for a room with valid local measurements. Existing zone APIs remain available for compatibility.

- `GET /api/v1/rooms` returns `data.rooms`, `data.environment`, and `data.calculated_at`. Each room contains only its identity, home/floor, temperature, setpoint, humidity, air quality (CO2 in ppm), mode/power, reported thermostat demand/source/time, thermostat output, calculated/predicted demand and the safety fields `demand_valid`, `actuation_allowed`, `valid_until_unix`. Use `GET /api/v1/rooms?verbose=yes` for all fields (including revision, detailed calculation, source measurements, synchronization and forecast data). The single-room, configuration, history and demand endpoints are unchanged. Dashboard visibility/order is a browser/user/environment preference, never an API filter.
- `GET /api/v1/rooms/{id}` returns one room; `/demand` returns the demand subset; `/history?minutes=1440` returns the existing trend/performance data structure using newly collected physical room samples (not retroactively reconstructed from provider history). Allowed periods: 15, 30, 60, 360, 720, 1440, 10080, 43200 minutes.
- `GET /api/v1/rooms/{id}/configuration` returns settings, revision, available_sources and thermostats. Admins can `PUT` configuration with the returned revision and changed settings. Select temperature/humidity/air_quality source IDs from available_sources, choose aggregation `average`, `highest` or `latest`, reorder thermostat IDs in priority, and select setpoint_devices. Air quality is currently CO2 only. Tado Cloud zone data represents the zone, not individual physical sensors; select either the zone or its physical HAP sensor, not both. Local Shelly/HTTP measurements remain read-only.
- Admin/operator `PUT /api/v1/rooms/{id}/setpoint` accepts `{"revision":1,"temperature":21.5}`. `/mode` accepts `{"revision":2,"mode":"off"}` or `manual` (with temperature), `schedule`, or `timer` (temperature and minutes, in 15-minute increments). Manual mode defaults to permanent; schedule requires an eligible assigned Tado thermostat; local-only timer expires to OFF. For synchronized targets, a timer resumes the provider schedule. Revision mismatches return 409; reload before editing. A Tado zone is written once even if multiple selected thermostats belong to it. Shared zones across physical rooms cannot be selected as write targets.

**CoCoS contract:** use `power_demand` only when `demand_valid === true`, `actuation_allowed === true`, `environment` is production, `valid_until_unix` is strictly greater than the current time, and power_demand is numeric in 0–100. A valid zero is distinct from null. Never reuse an expired or invalid value; on network/API failure use CoCoS's independently configured safe fallback, boiler interlocks and minimum cycle protection. The room API does not directly operate a boiler. `heating_demand` is diagnostic and takes the first fresh valid value in priority order (including zero), never a sum. `predicted_power_demand` is optional, not the command. Predictions require fresh, consistent room history. Beta is test-only: `actuation_allowed` is always false, even when the calculated demand is valid. Production room actuation requires explicit `physical_control.enabled=true` and successful synchronization for any selected physical targets. A local configuration can be saved even if provider synchronization is unconfirmed; demand is withheld until a confirmed command or corrected configuration. Do not retry unconfirmed physical commands blindly.

## Public inventory and control (0.4.5-dev)

The following reads use the same tenant-scoped local cache as the dashboard and never trigger cloud discovery:

| Method and path | Response |
| --- | --- |
| GET `/api/v1/inventory` | Nested homes, zones and devices; cache timestamp |
| GET `/api/v1/zones` | Array of discovered zones, including provider, home, temperature, humidity, measurement timestamps, target, mode, connectivity, capabilities and cache timestamp |
| GET `/api/v1/zones/{id}` | One zone (404 if not found) |
| GET `/api/v1/devices` | Array of discovered devices with home, serial, connectivity, battery, capabilities and cache timestamp |
| GET `/api/v1/devices/{id}` | One device (404 if not found) |

Use the exact `id` from the list response. IDs are provider-qualified (for Tado Gen1, zone `tado_gen1:HOME_ID:ZONE_ID` and device `tado_gen1:HOME_ID:SERIAL`); URL-encode IDs in paths. No simulator rooms are returned, including when the cache is empty. A zone's sensor timestamps describe the provider measurement, not connectivity or cache refresh time. Individual device readings are not inferred from room readings.

Authorized admins/operators can issue the following physical zone commands (synthetic ID and examples):

- `PUT /api/v1/zones/tado_gen1%3A1%3A2/setpoint` with `{ "temperature": 21.5 }`: manual setpoint until the next schedule change by default. Specify `override` as `schedule`, `permanent` or `timer`; for a timer include `minutes`.
- `PUT /api/v1/zones/tado_gen1%3A1%3A2/mode` with `{ "mode": "off" }` or `{ "mode": "schedule" }`. For `manual` (or the legacy alias `heat`), include an explicit `temperature` and optional override; the API never guesses a setpoint.
- `PUT /api/v1/control` remains supported and unchanged. Include `zone_id` in its request body, unlike the zone-specific paths.

All three write routes use the same validation, tenant inventory lookup, global enable flag, online check, serialized provider control and audit logging. Devices remain read-only; old numeric simulator IDs are no longer valid on public zone routes. A successful response reports the command status (`verified` or `unconfirmed`); do not automatically retry unconfirmed commands. `control_enabled` indicates authorization and supported zone type, not current reachability. Temperature values must be 5–25 C in 0.1-degree steps; timer duration 15–1440 minutes in 15-minute steps. The public list response now uses real provider IDs, `mode` values (`off`, `manual`, `schedule`, or null), `cache_at` and per-sensor timestamps rather than the legacy simulator `updated_at`. This is an intentional API behavior change; update any clients that used the simulator routes. Existing simulator database data is preserved for development/testing.

## 0.2.1-dev
Admin bearer authentication required for tado endpoints. GET /api/v1/tado/status returns stored authorization, local quota, cache timestamp and configured interval. GET /api/v1/tado/discover reads cache. POST /api/v1/tado/refresh respects cache; POST /api/v1/tado/refresh?force=true bypasses cache if enabled. Both enforce local quota. POST start, poll, disconnect remain supported under /api/v1/tado/. No physical control.

## Historical performance (0.3.4-dev)

Authenticated GET `/api/v1/performance?kind=zone&home=1&id=tado_gen1%3A1%3A2&days=1&lower=0.2&upper=0.2` returns time-weighted metrics and observations for the authenticated tenant. For devices use `kind=device` and the serial as `id`. Allowed days: 1, 7, 30. Tolerances: 0–5 Celsius. Unknown intervals are excluded; coverage is relative to the requested window. No provider requests are made.

## User preferences (0.3.8)

GET /api/v1/user/preferences returns interface_mode and role for the authenticated user. PUT accepts {"interface_mode":"user"} or {"interface_mode":"advanced"}. This is a presentation preference, not a permission change.

## Audit (0.4.1-dev)

`GET /api/v1/audit` is authenticated and available to admin/operator roles only.
Returns `data.events` (up to 100 records, descending ID) and `data.next_cursor`
(null at the end). Pass `cursor` for the next page using the same filters.
Optional entity filtering requires all three parameters: `scope=zone|device`,
`home=<home ID>`, `id=<inventory zone ID or device serial>` (URL-encode values).
Current tenant inventory is used to validate entity identifiers. Device results
include associated room events when the provider reported the association at
recording time; this is not evidence of physical device initiation.
Optional filters: `origin` (`gateway_webapp`, `gateway_api`, `external_provider`,
`unknown`), `action` (`command_intent`, `command_result`, `setting_observed`,
`tolerance_save`, `tolerance_reset`, `simulator_setpoint`, `simulator_mode`),
`outcome` (`requested`, `verified`, `unconfirmed`, `observed`, `applied`), and
`from`/`to` (inclusive Unix seconds for observed_at). Unknown or invalid filter
values are rejected for recognized parameters.

Events contain entity scope, home, entity ID, observed/event times, action,
outcome, origin, actor/API key IDs, peer IP, evidence/confidence, command or
tolerance ID and before/after values. Unknown values are null. The command ID
links intent, result and at most one correlated observation. A verified result
means the provider overlay matched, not physical equipment verification. Never
retry an unconfirmed physical command automatically. External event_at is unknown;
observed_at is the gateway collection time. A correlated observation is not
independent proof of who physically initiated a change.

From 0.4.2, audit records include nullable `actor_name` (current tenant user email, not a historical snapshot). Existing actor IDs are retained.

## Control policy (0.4.3-dev)
`PUT /api/v1/control` supports heating zones only, for admin/operator roles within the authenticated tenant. Physical control defaults to enabled; set `physical_control.enabled` to boolean `false` to disable it globally. The legacy zone allowlist is ignored. Existing online-state and inventory validation still apply. `PUT /api/v1/performance/settings` rejects device scope; GET and reporting remain available. Existing device tolerance data is preserved.

## 0.5.0-dev: multiple accounts and homes

All existing authenticated inventory reads return the combined, deduplicated tenant inventory. GET `/api/v1/homes` lists homes, and GET `/api/v1/homes/{id}` retrieves one. `/api/v1/zones?home_id=...` and `/api/v1/devices?home_id=...` filter by home. Zone IDs remain `tado_gen1:HOME_ID:ZONE_ID`; devices remain read-only. Home visibility is a presentation preference only, not a permission boundary.

- GET `/api/v1/providers` (admin): list provider connection IDs, names and connection status; never tokens.
- POST `/api/v1/providers` (admin): `{"name":"Second account"}` creates a connection record.
- Existing `/api/v1/tado/{status|start|poll|disconnect|discover|refresh}` operations accept `?account_id=ID`. Omitted ID selects legacy account 1. `refresh` may also accept `force=true`. Complete authorization independently for each account.
- GET `/api/v1/user/homes` returns the authenticated user's hidden home IDs. PUT with `{"hidden_homes":["123"]}` replaces the preference. Empty array shows all; newly discovered homes are visible by default.
- GET `/api/v1/audit?home=123` filters by home; `visible_only=1` applies the current user's stored visibility to global audit. Existing entity queries remain available. Direct device observations and linked room events share the same audit records. Audit cursor is still the numeric event ID, with chronological ordering by observation time and ID.

### 0.5.1 home visibility

`GET /api/v1/user/homes` returns `hidden_homes` and safe provider summaries with `homes` membership. `PUT /api/v1/user/homes` accepts `{"home_id":"123","visible":false}` to update one preference atomically. The existing `hidden_homes` list replacement remains supported. Provider summaries contain no credentials; provider administration remains admin-only. A home shared across accounts has one visibility preference per user.

## Conditional room-temperature forecast (0.5.3-dev)

`GET /api/v1/zones` and `GET /api/v1/zones/{id}` include `temperature_forecast` per zone. Add `?forecast=true` to `/api/v1/inventory` or `/api/v1/homes` (including home detail) to include it there; ordinary dashboard polling does not calculate forecasts. The zone `/api/v1/performance` report includes the same field, independent of the historical reporting range. Device reports and command responses are unchanged.

`hours` contains four entries, each with `hours` (1–4), `at` (UTC Unix seconds), and `temperature_c` (Celsius or null). `as_of` is the calculation time; `observation_at` is the latest provider observation time, distinct from the sensor's measurement timestamp. `status` is `estimated`, `partial`, or `unavailable`, with a reason when a value cannot be estimated. The output also exposes the baseline, sample count, history span and slope in Celsius/hour.

The first model fits a straight line to observations from up to two hours of recent history, using the most recent consistent power/setpoint regime and anchoring at the current observed temperature. It requires at least three samples spanning 30 minutes, and rejects retained/offline readings, observation gaps above 45 minutes, and a current provider snapshot older than 45 minutes. Repeated unchanged sensor values are valid. A power or setpoint change resets the usable history. It does not predict future schedules, changing heating demand, outdoor conditions, solar gain or thermal saturation. Do not interpret the estimate as a guaranteed outcome or use it alone to automate heating. The prediction is recalculated on read, not stored. Trend displays a separate dashed forecast through four hours ahead; the forecast does not affect measured KPI calculations.

## Device room membership (0.5.6-dev)

Device records in the inventory, homes and public device read endpoints now include `zones` (a list of objects with `id` and `name`) and `room_name` (the name when exactly one zone is associated, otherwise null). Associations are derived exclusively from provider-reported zone device serial numbers within the same home. Multiple associations are retained; missing membership is represented by an empty list. No additional provider calls or permissions are required. Devices remain read-only.

### Heating demand (0.5.7-dev)
Zone read responses include `heating_demand` (percentage), `heating_demand_level` (0–3), `heating_demand_label` (`NONE`, `LOW`, `MEDIUM`, `HIGH`), and `heating_demand_at` (provider timestamp, when supplied). The Gateway mapping is 0%, >0–33%, >33–66%, >66–100%; these are not verified Tado internal thresholds. Missing or invalid percentages produce null for the percentage, level and label. Values are provider-reported requests, not measured delivered heat. Check connectivity and timestamps before using the demand for control. Historical performance points include `trend_demand` (online observations only, otherwise null). Existing regulation metrics are unchanged.

### Home metadata (0.5.8-dev)

Every zone and device object in inventory, homes and flat entity read responses includes `home_id` (the existing string home ID, e.g. `2348318`) and `home_name`. Existing response hierarchy, identifiers, fields, forecast options and home filters are unchanged. Names need not be unique; use the entity ID for identity. No additional provider calls.

### Conditional heating demand forecast (0.5.10-dev)

Each existing `temperature_forecast.hours` entry adds `heating_demand` (integer percent 0-100 or null). The forecast also adds `heating_demand_method: proportional_temperature_deficit` and `heating_demand_band_c: 2.0`. For an ON zone with a valid forecast and target, demand is `round(clamp((target_temperature - temperature_c) * 50, 0, 100))`, using the returned rounded temperature. For a fresh valid OFF observation, demand is zero at every horizon even if temperature history is insufficient. Otherwise unavailable, stale, offline or invalid observations or unavailable predictions yield null. The current power and setpoint are assumed unchanged. Example for target 21 C: predicted 19.9, 20.3, 20.7, 21.1 C gives 55, 35, 15, 0 percent respectively.

The result is an uncalibrated temperature-deficit estimate, not a forecast of provider-reported heating power, delivered heat, or a boiler command. Heat loss may require nonzero actual demand at the target. No schedules, equipment capacities, thermal response to changed output, or WTW/boiler logic are modeled. Existing forecast eligibility, temperature values and actual `heating_demand` are unchanged; no additional provider calls or queries. All endpoints that already include temperature forecasts include the new fields. Do not use this estimate alone to automate heating.

### Provider operational health (0.5.12)

`GET /api/v1/providers`, `GET /api/v1/user/homes` (provider summaries), and admin-only `GET /api/v1/tado/status?account_id=2` include an additive `health` object. Stored `connected` authorization is unchanged and is not proof of successful cloud communication. Example:

```json
{"status":"budget_exhausted","reason":"Daily request budget exhausted. Local limit or previous upstream rate limit reached.","last_success_at":1795928148,"last_failure_at":null,"next_refresh_at":1795996800,"retry_is_monitoring_only":false}
```

Statuses: `operational` (recent successful cache, no known current failure), `disconnected`, `disabled` (in summaries), `stale`, `budget_exhausted`, `rate_limited`, `authorization_failed`, `refresh_failed`. Epoch timestamps are UTC seconds, or null. For a known cooldown `retry_is_monitoring_only` is true; manual refresh may still be possible. A quota date rollover allows another attempt but does not guarantee provider acceptance. A legacy full quota cannot distinguish a prior HTTP 429 from local budget use. The budget counter is not an exact cloud request count. A newly observed HTTP 429 is recorded when the shared state directory is accessible.

`PUT /api/v1/providers/{id}` with `{"name":"New name"}` renames the tenant-owned account (admin only). Existing `POST /api/v1/tado/start?account_id={id}` may now start reauthorization of a connected account; the old encrypted credentials remain until successful authorization. Existing `poll` and `disconnect` actions retain their authorization checks. Refreshes do not cancel pending reauthorization when renewing an existing access token.

### Provider pause (0.5.13)

Admin-only `PUT /api/v1/providers/{id}` with `{"enabled":false}` pauses one tenant-scoped provider; `{"enabled":true}` resumes it. The value must be a JSON boolean. The existing `{"name":"..."}` request remains supported separately. Successful pause/resume returns `data.id` and `data.enabled`. No cloud request is made by this setting change.

`GET /api/v1/providers`, `GET /api/v1/user/homes` provider summaries and `GET /api/v1/tado/status?account_id={id}` include the boolean `enabled`. `connected` still indicates stored authorization, independent of `enabled`. Disabled health status has no retry timestamp. Automatic monitoring, authorization start/poll, manual refresh, forced refresh and physical control are blocked for disabled accounts; direct attempts return HTTP 403. Cached discovery, status and explicit disconnect remain available. An in-flight provider operation must finish before a pause can succeed; a busy lock can reject the change, in which case retry later.

Cached homes, zones and devices remain readable. `provider_enabled=false` and `data_stale=true` identify paused data; `control_enabled=false` for affected zones. Four-hour forecasts are unavailable (`reason=provider_disabled`, null temperature and heating demand predictions). For homes shared across accounts, an enabled connected account is preferred over a disabled one; the normal freshness/tie-break rules apply within each enabled/disabled group. Cache timestamps and readings are not rewritten. External consumers must treat paused readings as stale, not as new measurements or a zero heating demand. Resume uses stored credentials and normal quotas/refresh intervals/cooldowns.

## Experimental HAP readings (0.5.18-dev)

The read-only inventory, zone and device endpoints expose a nested `hap` object for unambiguous fresh serial matches. `GET /api/v1/zones/{id}?hap=true` optionally uses HAP temperature/humidity when newer than Cloud and observed within 300 seconds. The `*_source` and `*_timestamp_kind` fields distinguish HAP observations from Cloud sensor timestamps. No HAP heating-demand percentage is synthesized. Existing Cloud control and default top-level zone readings are unchanged. Admins can reconcile legacy local provider associations via `POST /api/v1/providers/hap/reconcile` and remove an unused provider via `DELETE /api/v1/providers/{id}`. Removal refuses live credentials, paired bridges and legacy primary account 1.

## 0.5.24 measurement channels

See [MEASUREMENTS.md](MEASUREMENTS.md) for registration, room assignment, sample ingestion, history and additive zone measurement results. Legacy control and forecast fields are unchanged. Admin-only writes; existing tenant-scoped reads.


## Independent topology (0.5.28-dev)

See [TOPOLOGY.md](TOPOLOGY.md) for administrator-only `/api/v1/topology` routes and operations. Existing bearer-authenticated inventory and control APIs remain unchanged.
