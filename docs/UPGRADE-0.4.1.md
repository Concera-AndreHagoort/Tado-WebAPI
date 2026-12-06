# Upgrade to 0.4.1-dev (development candidate)

From the accepted 0.4.0-dev release. Keep the existing database, configuration,
API keys, physical-control allowlist and systemd monitor. No new configuration
is required. This candidate has not passed database or live acceptance tests.

1. Verify the SHA256 file and extract the archive into a new versioned directory.
2. Back up the database, configuration and current symlink targets. Test first on
   an isolated database/server. Do not run setup.php on an existing installation.
3. Run `./migrate.sh --dry-run` using the existing configuration to inspect
   pending migration 008. After backing up the database, run
   `./migrate.sh --upgrade` with an account authorized to create the new tables.
   Alternatively, apply `migrations/008.sql` through the authorized MySQL client.
   Migration 008 creates only three tables; migrations 001–007 are unchanged.
   A partially applied migration can be retried; MySQL DDL is not transactional.
4. Run `./migrate.sh --check` and `./install.sh --check`. The check is read-only.
   `./install.sh --upgrade` also applies migration 008 after preflight.
5. Use your existing climate-gateway-upgrade utility to activate the new release
   only after the checks pass. Verify the public symlink, authenticated health
   endpoint (0.4.1-dev), browser login, inventory, audit page and entity tabs.
6. Verify the monitor timer, journal and fresh monitoring samples. No timer or
   shared PHP-FPM configuration change is needed. Check that existing history
   remains readable and a new observation does not manufacture an audit event.
7. If needed, revert to the previous release using your existing rollback
   procedure. Leave the additive tables in place; do not drop audit history.
   The old application does not write the new audit tables. A gap while running
   older code may make attribution after reactivation unknown.

## Audit behavior

Advanced mode exposes audit to admin/operator accounts. The API enforces roles
and tenant isolation regardless of mode. A provider room association is not
proof that a device initiated an event. The first complete online observation
establishes the baseline. The new unified audit begins with this release; prior
command and tolerance audit records remain untouched and are not backfilled.
Provider polling cannot identify a specific external person, app, physical
thermostat or schedule. Only peer IP from REMOTE_ADDR is stored, not arbitrary
forwarding headers. Review retention and IP access/privacy before production.

Run the disposable-database tests described in TEST-REPORT-0.4.1.md before
accepting this release. Do not send real thermostat commands during automated tests.
