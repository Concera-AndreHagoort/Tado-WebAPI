# Climate Control — one-time clean start

## The result

Use this bundle instead of the earlier v0.5.29 deployment bundle. It performs the single reset you requested. Later upgrades preserve the data.

| Environment | Application | Address | Fresh database |
|---|---|---|---|
| Production | v0.5.30-dev | https://climate-control.hagoort.org/ | `tado_gateway_production` |
| Beta / test | v0.5.30-dev | https://climate-control.hagoort.org/beta/ | `tado_gateway_beta` |

Both environments use the same complete application version. Each has its own database, database password, administrator password, API key, Tado encryption key, runtime state and service names. They can be upgraded independently later.

The release is based on the supplied v0.5.28-dev source and the v0.5.29 environment, inventory and audit fixes. v0.5.30 adds the clean-start deployment route and the environment-specific application manifest needed to use one build in both environments. These are development versions; the production environment name does not change that release status.

## 1. Download and unpack

Save `climate-control-v0.5.30-clean-start.zip` in `/home/concera/tado/chatgpt`.

As root on `cocos-vos18`, run:

```bash
cd /home/concera/tado/chatgpt
python3 -m zipfile -e climate-control-v0.5.30-clean-start.zip .
python3 ./climate-control-upgrade --fresh-start --version 0.5.30-dev --check
```

The inner `climate-gateway-v0.5.30-dev.zip` must stay compressed. Its matching SHA-256 file is included. The launcher checks the exact package bytes it will use. It only searches the top level of the source folder; `@fossils` is never searched.

Source files and their parent directories must not be writable by other users/groups. The source folder may belong to `concera` or root. Do not recursively change ownership of `/home/concera`.

## 2. Check the reset plan

```bash
python3 ./climate-control-upgrade --fresh-start --version 0.5.30-dev --plan --db-host 127.0.0.1 --db-user root
```

This verifies the packages, server dependencies, database access and site integration, then lists what will be reset. It does not erase the installation. If MySQL asks for its administrator password, enter it at the hidden terminal prompt. Do not put that password in a command or send it in chat.

The command can use an existing MySQL login path instead:

```bash
python3 ./climate-control-upgrade --fresh-start --version 0.5.30-dev --plan --db-login-path climate-admin
```

Use the login-path example only if that login path already exists. Working MySQL client defaults also allow you to omit the database connection options.

If the plan fails, fix the reported issue before applying. Do not manually delete files or databases to get past a preflight error. In particular, a shared database account, an unknown writer, a different vhost layout or a symlink outside the defined application paths needs an explicit resolution.

## 3. Perform this one reset

After the plan passes, run the same command with `--apply`:

```bash
python3 ./climate-control-upgrade --fresh-start --version 0.5.30-dev --apply --db-host 127.0.0.1 --db-user root
```

Enter the email address to use for the new Climate Control administrator when asked. This creates a separate administrator in each database. Their generated passwords and API keys differ. The email is a login identifier; the installer sends no email. It is not your Tado authorization.

**This command deletes the old application data. It does not create an old-data backup.** Existing Climate Control deployment backups in the defined reset scope are also removed. Do not use this command for later version updates.

The installer performs these steps:

1. Verifies the server again before making changes.
2. Places this application's routes in maintenance.
3. Cancels the old application timers, stops the application services and retires their definitions and state.
4. Prevents the retired database accounts from reconnecting and closes remaining connections belonging to the retired application.
5. Removes the old application databases, configuration, tokens, local pairings, snapshots, monitoring state, installed releases and owned deployment backups.
6. Creates two clean databases and their schemas, with one new administrator in each. It inserts no demonstration rooms or old provider accounts.
7. Installs the new application in both environments, builds their separate PHP pools and service definitions, and checks their database identities and web routes.
8. Installs the permanent `climate-control-upgrade` command and records a completed reset.

Fresh background schedules are disabled initially. Start the intended new schedules after connecting providers, as described below. Old enabled/active states are not inherited.

Once this reset has completed successfully, another fresh-start operation is refused. Use the normal upgrade commands. The guard is recorded before the new routes open: a failure at or after activation also blocks another reset, because new data might already exist. Read the printed reset journal/error and complete forward repair. A failed reset before activation can be retried explicitly after correcting its cause. Nothing automatically restores the deleted data. After a reset failure the application stays in maintenance with its writers stopped.

## What is reset

The database scope is exactly `tado_gateway_chatgpt` (legacy), `tado_gateway_production` and `tado_gateway_beta`. The old schemas are removed; only the new production and beta schemas are created. Dedicated application DB accounts are retired after the preflight checks their scope. The installer does not guess that an account shared with another application is safe to remove.

Reset application data includes users, password hashes, browser sessions, API keys, passkey registrations, provider accounts, OAuth access/refresh tokens, outstanding authorization codes, home/device caches, history, measurements, topology, audit records and local HAP pairing files.

The old and new application unit namespaces are `climate-gateway`, `climate-control-production` and `climate-control-beta`. The reset checks their services/timers, cancels the existing schedules and rebuilds the new environment definitions. The host preflight also checks for other scheduling references that could restart an old writer.

The reset is scoped to Climate Control. Apache, PHP-FPM, MySQL and TLS remain the shared server infrastructure. In particular, certificates under `/etc/climate-gateway/tls` must remain available. A reusable HAP Python dependency environment contains program dependencies, not your pairings, and can be reused after validation. The download folder and its `@fossils` software archive do not become runtime state.

This is an application reset, not a forensic erasure of the whole server. Shared system journals, MySQL binary logs and backups outside the application's known reset directories are not purged.

## 4. Sign in with the new credentials

Read these on your server as root:

```bash
cat /etc/climate-control/production/initial-credentials.json
cat /etc/climate-control/beta/initial-credentials.json
```

Open the relevant address and sign in with that environment's new administrator email/password. API-key sign-in is also available. Keep these credential files private.

Old keys do not work in either environment. Update CoCoS or another API client with the new key for the environment it should use. Do not copy production's key to beta.

For a clean browser start, clear site data for `climate-control.hagoort.org`, close existing app tabs and reopen the two addresses. The two paths share one browser origin, so clearing site data clears browser state for both. Remove old installed-app shortcuts if needed, then install the production/beta app again from its own address. The new build gives them distinct app identities.

## 5. Authorize Tado Cloud again

Do this separately in each environment that needs Cloud data:

1. Click **Advanced mode** (layers icon) to reveal the administrator pages.
2. Open **Providers** and choose **+ Add provider**.
3. Choose **Tado · Cloud API**, enter a provider name and choose **Connect provider**.
4. Follow the new Tado authorization link/code and sign in to the intended Tado account.
5. Return to Climate Control and choose **Check authorization**.
6. Check that the expected homes and devices appear.

This creates fresh local authorization. It does not delete your Tado account, its homes or its heating schedules. Removing stored tokens from this server is not a request to revoke authorization at Tado's servers.

Tado documents this device-code authorization flow here:
https://support.tado.com/en/articles/8565472-how-do-i-authenticate-to-access-the-rest-api

## 6. Start the new monitoring schedules

After production's intended provider account is connected:

```bash
systemctl enable --now climate-control-production-monitor.timer
```

If beta should also poll its connected Cloud provider:

```bash
systemctl enable --now climate-control-beta-monitor.timer
```

Each environment keeps its own data. Separate databases do not create separate Tado quotas or guarantee independent vendor authorization for the same Tado account.

Production physical control starts disabled in `/etc/climate-control/production/config.php` under `physical_control.enabled`. Enable it when the intended inventory and API clients are ready. Beta always blocks physical heating-control writes in the application, even if its config requests them.

## 7. Local HAP / HomeKit, if used

The reset removes the gateway's local pairing credentials. A Tado Internet Bridge may still hold its previous HomeKit pairing. If it reports that it is already paired and cannot be connected again, use the bridge's HomeKit reset procedure before pairing it to the new environment.

Tado's official V3+/earlier Internet Bridge procedure is to remove it from Apple Home if it is listed there, keep it powered, then hold the **rear factory-reset button for at least 10 seconds** until the LEDs flash. Five flashes confirm the reset. This clears **all HomeKit pairing data on that bridge**, including connections to other HomeKit controllers. Tado says the rooms and the pairing between Tado heating devices remain intact.

Official procedure:
https://support.tado.com/en/articles/3387334-how-can-i-reset-the-homekit-configuration-of-the-internet-bridge

Only perform this bridge reset when you intend to reconnect its HomeKit controllers. It is separate from fresh Cloud authorization.

If the installer detected a valid HAP dependency environment, it creates fresh HAP service definitions with no pairings. For production, start them with:

```bash
systemctl enable --now climate-control-production-hap.service
systemctl enable --now climate-control-production-hap-monitor.timer
```

Then use **Providers → + Add provider**, select the discovered bridge, choose **Connect** and enter its HomeKit setup code. Assign each bridge to the intended environment; do not copy pairing files into both. To commission a separate bridge in beta, use the equivalent `climate-control-beta-hap.service` and `climate-control-beta-hap-monitor.timer`.

If HAP dependencies were not present, the reset plan says so. `--with-hap` makes their availability mandatory; the installer does not download OS/Python dependencies or silently invent a replacement environment.

## Later versions: keep the data

Place a new complete release ZIP and its matching checksum directly in the source folder.

Upgrade beta first:

```bash
climate-control-upgrade --auto
```

Upgrade production explicitly to the version you have tested. For example, when a future v0.5.31-dev package exists:

```bash
climate-control-upgrade --target production --version 0.5.31-dev
```

These commands preserve the selected environment's database, users, passwords, API keys, provider authorization, HAP state and history. They back up the target before any required forward schema migration. They retain the other environment's database and release selection. An identical active package is a successful no-op. They never invoke a reset because a file/database is missing; a damaged installation produces an error.

Production and beta can run different versions after the initial setup. Normal upgrades retain the enabled/active state of their respective schedules. The installer does not save `--fresh-start` as an upgrade preference.

The `--initialize` option belongs to the old data-preserving legacy split and is not used in this fresh-start procedure. No GitHub publication happens automatically.

## Host requirements and troubleshooting

The installer expects the existing MySQL/Percona 8.0 or 8.4 server and matching PHP CLI/FPM 8.2–8.4 with the application's extensions. It validates Apache before changing routes. The enabled site must use the exact DocumentRoot `/var/www/vhosts/tado-gateway/by-chatgpt/httpdocs/public`.

If the site uses a different local address, TLS authority or health origin, the launcher accepts `--health-url https://HOST`, `--health-address IP`, `--ca-file PATH` and `--vhost-file PATH`. Use values matching the actual existing site. TLS certificate verification remains enabled. Passing a vhost file does not authorize changes to an unrelated site.

Connection/health choices are remembered for later upgrades, but an entered DB administrator password is not saved. Unattended upgrades need existing MySQL client credentials or a login path. Both application configs and initial credentials are stored outside the web root.

The source bundle and isolated tests cannot prove the live server's exact Apache/systemd/FPM configuration. That is why the on-host preflight and routed checks are part of the command. If one fails, send its nonsecret error text and the printed phase. Keep passwords, API keys, tokens and config contents private.
