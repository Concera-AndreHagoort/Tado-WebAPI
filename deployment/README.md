## v0.5.43-dev

Normal upgrades apply additive migration 020 (tile preferences and local failure counter). Existing target-only monitoring repair and launcher behavior are unchanged. See START-HERE.md.

## v0.5.42-dev

Normal upgrades apply additive migration 019 for cached raw provider responses and forecast snapshots. Existing monitoring and launcher behavior are unchanged. See START-HERE.md.

## v0.5.41-dev

Normal upgrades apply additive migration 018 for HAP bridge association metadata. No pairing or unpairing is performed by deployment. Existing target-only automatic monitoring repair remains in place. See START-HERE.md.

## v0.5.40-dev

Normal upgrades apply additive migration 017 for local provider settings and retain the existing target-only automatic monitoring repair. No automatic HAP pairing or unpairing is performed. See START-HERE.md.

## Normal upgrade behavior from v0.5.39-dev

`climate-control-upgrade --auto` provisions and verifies HAP and both monitoring timers for beta. An explicit production upgrade does the same for production only. Same-release reruns check and repair infrastructure; existing pairing stores are never reset. The historical explicit fresh-start helper remains unchanged and is not intended for updating existing installations.

# Climate Control deployment hooks

Use the permanent `climate-control-upgrade` launcher. It copies and verifies each
release ZIP before running a hook. The two hooks have different purposes.

| Hook | Use | Data behavior |
|---|---|---|
| `fresh.sh` → `fresh.py` | Explicit one-time `--fresh-start --version 0.5.30-dev --apply` | Erases old application data and provisions both environments |
| `deploy.sh` → `deploy.py` | Later beta `--auto` or explicit production version | Preserves the selected environment's data and backs it up before migration |

The complete user procedure is in `START-FRESH.md` at the release root and in
`application/docs/INSTALL.md`. Do not invoke the internal hooks directly.

## Fresh start

The reset is scoped to `/var/www/vhosts/tado-gateway/by-chatgpt/httpdocs` and the
known application configuration, runtime and service paths. It requires the
existing Apache site and PHP/MySQL infrastructure, but it does not need a working
legacy database, administrator, release symlink or authorization.

Both environments receive the same complete v0.5.30 application and schema 015.
Production uses `tado_gateway_production`; beta uses `tado_gateway_beta`. The old
`tado_gateway_chatgpt` schema is also removed. Every environment receives new
database credentials, Tado key, administrator password and API key. Only one
tenant, administrator and API key are seeded; no demo rooms or provider data are
inserted.

Preflight verifies path boundaries, exact database/account scope, matching local
DB transport, administrator privileges, PHP-FPM availability, Apache routing,
known and unexpected schedulers, and reusable HAP dependencies where present.
Literal identities in old PHP configurations are parsed without executing PHP.
An unknown/shared account, custom writer or unsafe deletion path stops before
the reset.

Apply verifies maintenance responses, stops timers before services, locks retired
DB accounts, closes their connections, then drops the scoped databases/accounts
and removes old state, configuration, releases, service definitions and owned
backups. It creates no copy of old data. Existing TLS files and shared server
services remain infrastructure for the new installation.

New application timers and HAP services are installed disabled and stopped; no
old enabled/active state is inherited. Cloud authorization and local HAP pairing
must be commissioned again. Deleting local state does not revoke a remote OAuth
grant or remove HomeKit pairing data from an Internet Bridge.

The reset records its consumed marker before public routes reopen. Once that
point is reached, a repeat reset is refused even if the last health check fails.
This prevents deleting data that might have been written after route exposure.
Failures before exposure may be retried explicitly after the reported cause is
fixed. Failures after exposure require forward repair. The private reset journal
is under `/var/log/climate-control-reset`; it is not an old-data backup.

## Ordinary upgrades

Normal upgrades validate the recorded target database identity. Fresh beta uses
`tado_gateway_beta`; the earlier preserving split's `tado_gateway_chatgpt` name
is still supported for those installations. A missing fresh database identity is
an error. No error or missing file automatically triggers fresh initialization.

The normal hook backs up the target configuration, SQL and quiesced runtime state
under `/var/backups/climate-control`. It applies a maintenance gate scoped to the
target, stops its writers, waits for its DB connections to drain, installs an
immutable release, checks/forward-migrates schema only as needed, checks the
target PHP-FPM pool and web routes, then resumes the saved unit states.

Users, API keys, provider credentials, history, HAP pairings, configuration and
the one-time reset markers are retained. The other environment's database and
release pointer are retained. Apache and PHP-FPM are shared processes and may
receive a graceful configuration reload.

An identical active version/digest is a successful no-op. A version/schema
downgrade, partial release path or same-version/different-digest overwrite is
refused. Once an existing DB migration or new-service resumption has begun,
failure handling keeps the affected routes in maintenance and follows the
recorded recovery procedure; it never silently restores SQL over newer data.

The legacy `--initialize` split remains a separate explicit compatibility
operation in the normal engine. It is not the reset procedure and is not a
default for later upgrades.

## Validation and live-host acceptance

The included regressions cover path/account boundaries, reset and upgrade
dispatch, unit stop order, failure handling, one-time markers, environment
configuration, migration behavior, immutable pointers and FastCGI framing.
Actual isolated Percona tests exercise account retirement, connection termination,
both clean schemas, independent credentials and preservation through the normal
schema path. See the release validation record.

Apache/systemd/root filesystem transitions are exercised by mocks in this
workspace. The actual host preflight and routed checks remain part of applying
the release. No live server, Tado API or heating hardware was modified during
development.
