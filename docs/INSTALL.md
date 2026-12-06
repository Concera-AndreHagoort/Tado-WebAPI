# Climate Gateway — normal beta upgrade

Use the current manifest and changelog for version-specific changes. The standard upgrade preserves data. Leave production unchanged while testing beta.

## Install

Copy the ZIP and SHA256 file into the existing release source folder, then run:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v<VERSION>.zip.sha256
climate-control-upgrade --auto
```

Replace `<VERSION>` with the actual version. The existing launcher and deployment hooks back up the target environment, apply the schema migration and verify monitoring infrastructure. Pairing credentials, users, configuration, assignments and historical data are retained by the normal upgrade path. No new service, PHP XML extension or manual package installation is required; XML conversion uses the existing system Python 3 standard library. The existing PHP cURL extension is required. Do not invoke the historical fresh-start helper on an existing installation. Follow installer recovery instructions if migration fails; do not restore an old SQL dump automatically.

## Generic HTTP API provider

1. Open Providers > Add provider > Generic HTTP API.
2. Enter a name, URL, request method, response format and synchronization interval (minimum 60 seconds; default 300). Configure optional custom request headers as a JSON object; for example `{"Authorization":"Bearer YOUR_TOKEN","Accept":"application/json"}`. For Basic authentication, use the standard Basic authorization header with a Base64-encoded username and password. Use HTTPS for credentials. Enter the POST body and Content-Type header as appropriate for the remote API.
3. Test the connection. Browse the returned structured response and select fields. Assign a measurement name, canonical quantity, optional semantic role, multiplier, offset, optional numeric value map and timestamp path. Save the provider after selecting valid mappings.
4. Open the device in Devices or Topology and use its Topology tab to link the device to a home or room. Measurement channels and their histories appear in the existing measurement facilities. The configured semantic role is shown on generic device measurements; it does not automatically override an existing room's selected measurement source. Configure specific zone source assignments separately where supported.

POST sends a real request on test, save and automatic monitoring. Only configure an endpoint that is safe to call repeatedly. Explicit acknowledgement is required, including in beta; the application cannot guarantee that an arbitrary POST endpoint is read-only. Requests are bounded by time and response size; redirects, proxies, embedded URL credentials and unsafe addresses are prohibited. The connection is resolved and pinned to a verified IPv4 address. HTTPS certificates are verified. No executable mapping expressions are supported.

Public IPv4 endpoints are supported by default. To access a trusted private LAN endpoint, the server administrator must add its exact RFC1918 IPv4 address to the target environment's existing protected config array (not the browser). For example:

```php
'generic_http_allowed_lan_ips' => ['192.168.3.120'],
```

Only add actual trusted data sources, not server management interfaces. Loopback, link-local, metadata/reserved addresses and noncanonical numeric hostnames are always prohibited. Private IP credentials also require HTTPS headers; no self-signed TLS bypass. The allowlist is empty by default. No config edits are needed for a public HTTPS API. IPv6 and redirect-following are not implemented. Request configuration, including URL/body/headers, is encrypted using the existing environment key. Existing secrets are retained on editing when omitted. Changing the URL requires explicitly supplying replacement headers and body (to prevent forwarding credentials). Use `{}` to clear headers; changing the method to GET clears the body. Raw response redaction is best-effort; do not use endpoints that return sensitive information or embed secrets in measurement values.

## Mapping examples

Paths use JSON Pointer syntax, not unrestricted JSONPath/XPath. Nested keys and array indexes are supported; escape `~` as `~0` and `/` as `~1`. UTF-8 XML is converted into a tree with element names, repeated children as arrays, attributes prefixed `@`, and `#text` for mixed element text. DTDs/entities are rejected. Raw XML bytes are not retained.

- `/current/temperature` -> Temperature (C), role outside temperature, factor 1, offset 0. For Fahrenheit use factor `0.5555555555555556`, offset `-17.77777777777778`.
- `/current/humidity` -> Humidity (%), role outside humidity.
- `/boiler/status` -> Numeric status; value map `{"OFF":0,"ON":1}`.
- `/current/timestamp` can supply Unix seconds or ISO 8601 with an explicit timezone. Otherwise retrieval time is used. Invalid, missing, out-of-range or future actual values are not stored as measurements.
- For a forecast array of objects, select an example field, then use `/forecast/*/temperature` and timestamp `/forecast/*/time`, enable Forecast array. For parallel arrays use `/hourly/temperature/*` and `/hourly/time/*`; lengths must match. Forecasts are limited to 500 points per mapping within 14 days. They are stored as the latest forecast snapshot, not actual measurement history, and shown in the device overview. They are not yet inputs to heating predictions or energy attribution.

Existing canonical quantities include temperature, humidity, pressure, wind speed, precipitation, power, energy, gas volume, voltage, current, water flow, light and CO2. Custom numeric and status values are unitless; include a custom unit in the label if needed. Arbitrary text remains inspectable in the raw response and can be mapped to numeric status; free-text time-series and full JSONPath/XPath are deferred. Old channel history is retained when a mapping changes; the current device view shows active mappings only. Connection testing in this release is a real test, but the development fixtures do not call any real remote API.

## Devices

Devices are grouped by provider account, with Cloud homes nested within each account, and independent local provider/HAP groups. All groups start expanded. Expand/Collapse all, search and dynamically generated device type filtering apply to the Devices page. Collapse preferences use browser localStorage scoped to user and environment; they do not sync across browsers. Existing Dashboard collapse and Topology behavior are unchanged. Shared device tiles and popup headers use locally bundled schematic device thumbnails, with existing type icons as fallback. These are original illustrations, not official product photos.

The administrator-only **Raw data** tab in the shared device popup shows the cached Tado Cloud device object, matching HAP accessory data from local snapshots, and new local provider responses after a successful synchronization. Select a source, switch between formatted JSON and expandable tree, search, copy or download. No extra Cloud requests are made. Older HAP snapshots without original accessory diagnostics and existing local devices that have not yet synchronized may have no raw data. Credentials are excluded/redacted where identifiable; arbitrary external response secrets cannot be guaranteed to be recognized. Raw data is read-only, scoped to the current tenant, and not available to bearer-key API clients.

## Beta acceptance

Verify the live migration, `climate-control-upgrade --auto`, provider test/save/monitoring using a known read-only API and then a real weather endpoint. Check that the mapped values and units match the provider, timestamps are correct, history advances, and forecasts appear separately. Confirm device filtering, persistent collapse across actual browser reloads, raw Cloud/HAP selection and existing Homey/Shelly operation. Live PHP cURL transport, MySQL migration, systemd deployment and physical devices were not tested in this build environment. The preceding v0.5.41 HAP limitations and manual matching follow-up remain unchanged.

## Device tile preferences and Homey P1

See `UPGRADE-0.5.43.md` for measurement selection, daily energy estimates and P1 polling details.
