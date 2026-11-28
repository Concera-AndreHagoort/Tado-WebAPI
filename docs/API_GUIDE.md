# API guide
All endpoints require `Authorization: Bearer YOUR_KEY`. GET /api/v1/zones lists tenant-scoped simulated zones. GET /api/v1/system/health checks database access. PUT /api/v1/zones/{id}/setpoint accepts {"temperature":21.5}; PUT /api/v1/zones/{id}/mode accepts {"mode":"off"} (heat, off, schedule). Success uses data/meta; errors use application/problem+json. Use curl --cacert with a private CA. No live tado commands are implemented.

## 0.2.1-dev
Admin bearer authentication required for tado endpoints. GET /api/v1/tado/status returns stored authorization, local quota, cache timestamp and configured interval. GET /api/v1/tado/discover reads cache. POST /api/v1/tado/refresh respects cache; POST /api/v1/tado/refresh?force=true bypasses cache if enabled. Both enforce local quota. POST start, poll, disconnect remain supported under /api/v1/tado/. No physical control.

## Historical performance (0.3.4-dev)

Authenticated GET `/api/v1/performance?kind=zone&home=1&id=tado_gen1%3A1%3A2&days=1&lower=0.2&upper=0.2` returns time-weighted metrics and observations for the authenticated tenant. For devices use `kind=device` and the serial as `id`. Allowed days: 1, 7, 30. Tolerances: 0–5 Celsius. Unknown intervals are excluded; coverage is relative to the requested window. No provider requests are made.

## User preferences (0.3.8)

GET /api/v1/user/preferences returns interface_mode and role for the authenticated user. PUT accepts {"interface_mode":"user"} or {"interface_mode":"advanced"}. This is a presentation preference, not a permission change.
