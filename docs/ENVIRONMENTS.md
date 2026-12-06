# Production and beta deployment context

The same v0.5.30 application source runs in production at `/` and in an independently configured beta at `/beta/`. Each environment has its own installed release tree, private configuration, database and state directories. The explicit fresh-start workflow resets both environments; later ordinary upgrades retain the selected environment's data.

## Runtime contract

Each dedicated PHP-FPM pool and systemd service sets `CLIMATE_ENVIRONMENT` to `production` or `beta` and `CLIMATE_CONFIG` to its private configuration file. `CLIMATE_BASE_PATH` is empty for production and `/beta` for beta. Inconsistent values fail closed. Requests handled by the PHP entry point return `X-Climate-Environment` so deployment checks can verify pool routing.

| Variable | Production default | Beta default |
|---|---|---|
| `CLIMATE_HAP_STATE` | `/var/lib/climate-control/production/hap` | `/var/lib/climate-control/beta/hap` |
| `CLIMATE_HAP_SOCKET` | `/run/climate-control-production-hap/control.sock` | `/run/climate-control-beta-hap/control.sock` |
| `CLIMATE_MONITOR_STATE` | `/var/lib/climate-control/production/monitor` | `/var/lib/climate-control/beta/monitor` |
| `CLIMATE_PASSKEY_AUTOLOAD` | `/var/lib/climate-control/production/passkeys/vendor/autoload.php` | `/var/lib/climate-control/beta/passkeys/vendor/autoload.php` |

Explicit state/socket overrides must be absolute paths. PHP selects the explicit environment's monitoring directory, independent of another service's `STATE_DIRECTORY`. The HAP Python process accepts the same state and socket variables; `STATE_DIRECTORY` is its fallback. Sharing a root-owned, read-only dependency installation is permitted; runtime credentials and pairings are not shared.

Unpackaged source trees without `DEPLOYMENT.json` retain legacy defaults when `CLIMATE_ENVIRONMENT` is absent. An explicit production/beta context always requires an absolute `CLIMATE_CONFIG` before loading configuration. Installed releases contain a root-owned deployment receipt: missing environment/configuration, an invalid receipt, or an environment that disagrees with that receipt fails closed. This includes CLI migrations and monitoring, preventing an accidentally omitted variable from selecting the legacy beta database. The dual-environment installer must always set both variables explicitly.

## Requests and browser state

Production keeps `/api/v1/...`. Beta routes `/beta/api/v1/...` internally to the same API. `/beta` redirects to `/beta/`, retaining the query string. Assets and installation-manual links are relative. Session and passkey cookies use distinct names; beta's cookies have `Path=/beta/`, are host-only, Secure, HttpOnly and SameSite Strict. Production uses the `__Host-` prefix with `Path=/`; beta uses the `__Secure-` prefix because its cookie path is narrower. Theme preferences use separate storage keys.

The PWA manifest is served by `public/manifest.php` through the environment's PHP pool. Production uses the explicit identity `/` and beta `/beta/`, with distinct display names. Launch URLs, icons and scopes resolve relative to the manifest in each environment. The static manifest template omits `id`, so direct requests safely default to their resolved launch URL. The Web App Manifest standard resolves an explicit `id` against the start URL's origin, so a relative `id: ./` would incorrectly reuse the root application's identity (see https://www.w3.org/TR/appmanifest/#id-member). Each service worker only handles navigation to its own app entry and has no API or Cache Storage interception.

A shared hostname remains one browser origin. Path and cookie names prevent accidental mixing but do not form a security boundary against a compromised application. Both PHP pools also run under the configured Unix user; separate paths do not isolate that user's filesystem access.

## Provider execution and control

MySQL named locks include a SHA-256 digest of environment, configured DSN and tenant. All code paths use the same helper and stay within MySQL's 64-character name limit.

Beta always refuses physical heating writes at the API and Tado control layer, even when its configuration says physical control is enabled. Production preserves the existing explicit configuration policy. Device observations and historical data do not enable physical control. Separate databases, keys and runtime state are still required; do not activate duplicate copies of a live OAuth refresh token or physical HAP pairing in both environments.

### Optional beta thermostat synchronization test

By default beta cannot write to thermostats. An administrator may explicitly add `beta_room_setpoints => true` (PHP key: `'beta_room_setpoints'`) within the existing `physical_control` array in `/etc/climate-control/beta/config.php`. Keep `enabled` false. This authorizes only permanent manual room setpoints to selected, verified Tado/Shelly targets. It does NOT enable legacy control or CoCoS `actuation_allowed`. Use isolated test devices or coordinate with production; shared devices will physically change. Remove the flag or set it false after testing. No automatic enablement or deployment changes.
