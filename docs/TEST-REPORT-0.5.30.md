# Climate Control v0.5.30-dev — validation record

Prepared 6 December 2026 for the one-time clean start of production and beta.

## Scope and result

The release contains one application build for both environments, a separate explicit fresh-start hook, and the normal data-preserving upgrade hook. The fresh installer does not depend on retaining the old database, administrator, provider credentials or HAP state.

The clean database paths were tested on an isolated real **Percona Server 8.4.13-13**. Both environments initialized through migrations **001–015**, producing **31 tables** each. The normal upgrade schema path was then exercised against populated fixtures and preserved their contents.

No live server installation, Tado request, hardware pairing, heating control or GitHub publication was performed. Apache/systemd/FPM cutover still requires the on-host preflight and routed checks.

## Release selection and reset separation

**25 launcher regressions passed.**

The launcher verifies ZIP/checksum bytes in private staging, rejects unsafe archives and requires a common production/beta package with the fresh-start protocol. It does not recurse into `@fossils`.

Fresh start requires an explicit version. It defaults to a plan and requires `--apply` to erase anything. It cannot be combined with automatic beta upgrade, legacy initialization or separate beta-version selection. It ignores old saved upgrade settings and accepts explicit source/base overrides subject to the reset engine's scoped base check.

Normal `--auto` and explicit production-version commands invoke `deploy.sh`, never `fresh.sh`. Neither reset mode nor a reset preference is saved in the permanent launcher's configuration. Missing normal deployment metadata produces an error, not an automatic fresh start.

## Reset and normal deployment regression tests

**24 fresh-start regressions and 25 normal deployment regressions passed.** PHP-dependent static-configuration tests were executed with the available PHP runtime.

The reset checks include:

- Application database-account ownership, rejection of shared/global/role grants, identifier validation and schema wildcard handling.
- Refusal to recursively delete through symlink ancestors or nested mount points; interior symlinks are unlinked without following their targets.
- Read-only plan dispatch and explicit apply dispatch.
- Old timers stopped before services, failed-state clearing and refusal when an old writer remains active.
- Account locking before connection termination and deletion of only the defined databases.
- Detection of unknown Climate units and application cron references.
- Refusal to repeat a completed or already-exposed fresh start.
- Maintenance and stopped writers after a reset failure, without restoring old data or taking an old-data backup.
- Compatibility of later normal upgrades with `tado_gateway_beta` and the earlier `tado_gateway_chatgpt` beta identity.
- Preservation of the one-time-reset guard and the other environment in later deployment inventory updates.
- Reading literal identity fields from an old PHP configuration without executing its code; rejection of computed or ambiguous identities.

Normal deployment regression coverage includes environment-specific Apache routing, pool state/socket separation, correct maintenance scope, real connection-drain checks, immutable release pointers, rejection of same-version/different-digest overwrite, schema-forward-migration handling, target backup/recovery behavior, independent enabled/active timer state, and FastCGI response framing.

## Real database integration

The test ran an unpacked Percona distribution in its own local datadir and process. It did not install a database service into the operating system. Systemd operations and root filesystem ownership changes were substituted in this harness; SQL and PHP were real.

Verified:

1. A legacy application account was identified from its actual MySQL grants.
2. Its account was locked and an already-open application connection was terminated.
3. The three reset-scope schemas and old application account were removed.
4. An unrelated database and a similarly named database remained intact.
5. The production reset helper created both application schemas through migrations 001–015.
6. Each fresh schema contained exactly one tenant, one administrator and one API key. Every other application table was empty: no provider accounts, pending authorization, tokens, sessions, demo rooms, topology, audit history or measurements.
7. New administrator passwords, API keys and Tado encryption keys differed between production and beta. Password hashes verified correctly.
8. Each application's DB credentials could access its own schema but were denied access to the other environment and to a schema whose name would otherwise match unescaped SQL underscore wildcards.
9. Both configs disabled physical control at initialization.
10. Initialization refused a populated database.
11. Users, API keys, a provider token/cache and history records were seeded after setup. The normal deployment schema path preserved those records in both environments and did not report an unnecessary DDL migration.

The machine-readable result is included in `validation/PERCONA-RESET-RESULTS.json`. The accompanying Percona harness is a development fixture for the isolated unpacked runtime layout; it is not an installation command for the live server.

## Application checks

Passed:

- Syntax checks for all **63 application PHP files**.
- All **25 application PHP unit tests**.
- Actual PHP HTTP tests for production and beta: routes, assets, environment headers, separate cookies/API keys, configuration guards and beta control denial.
- Node URL and PWA policy checks.
- Chromium PWA test using the real PHP manifest endpoint: distinct app identity, registration, remembered sign-in, reload, offline navigation and logout, with no installability errors.

The new environment-aware manifest fixes the old beta-specific static manifest so the same build can serve production at `/` and beta at `/beta/`. Production and beta have distinct identities and display names.

The provider inventory, local HAP Devices display and transactional topology audit code is retained from the previously tested v0.5.29 changes. This release adds no unrelated feature work.

## What the live host checks still need to establish

The reset preflight validates local DB identity and administrative privileges, existing application DB account scope, the actual enabled vhosts, Apache modules, matching PHP CLI/FPM versions, an active required FPM service, deletion path safety, writer/scheduler inventory and applicable HAP dependency availability. The HAP check runs as the application user with isolated Python and requires the pinned aiohomekit version.

Apply verifies the maintenance responses before deletion, checks the newly initialized schemas, probes each dedicated PHP-FPM pool for the correct database, then checks the live routes. The one-time reset guard is recorded before the fresh routes can accept writes; a late failure requires forward repair rather than deleting potentially new user data.

The installer does not reset a physical Internet Bridge or revoke a token at Tado's authorization server merely by deleting local credentials. Those are separate external operations described in the start guide.

## Source and packaging

Application baseline: uploaded v0.5.28-dev archive, SHA-256:

`0b4cfba1ba2f9bfcc1d9c8031d72413561afb910ffd3c957002749769d4590d8`

The release incorporates the v0.5.29 environment/inventory/audit work and the reviewed v0.5.30 clean-start support. The original upload did not include a publisher checksum, so this recorded input hash identifies the received bytes rather than independently authenticating their publisher.

The delivered release and outer bundle are built deterministically, have matching SHA-256 sidecars and pass ZIP integrity checks. The final package is checked with the actual launcher in fresh-start, ordinary beta and explicit production selection modes. Live configuration, tokens, generated credentials, runtime state and deployment receipts are excluded from the delivery.
