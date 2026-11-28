# API guide
All endpoints require `Authorization: Bearer YOUR_KEY`. GET /api/v1/zones lists tenant-scoped simulated zones. GET /api/v1/system/health checks database access. PUT /api/v1/zones/{id}/setpoint accepts {"temperature":21.5}; PUT /api/v1/zones/{id}/mode accepts {"mode":"off"} (heat, off, schedule). Success uses data/meta; errors use application/problem+json. Use curl --cacert with a private CA. No live tado commands are implemented.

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
