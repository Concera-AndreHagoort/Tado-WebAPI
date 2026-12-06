# Historical standalone installer instructions

These apply to the original archive. Use INSTALL.md for the packaged production/beta deployment.

# Climate Gateway 0.5.28-dev — installation and administration

Development preview. Use an isolated local test network; do not expose this release directly to the internet. This release adds a fresh installer, not an unattended production deployment system. Debian 12 and 13 are installer targets; clean VM installation and real provider tests are still required.

## 1. Requirements

| Component | Debian 12 (bookworm) | Debian 13 (trixie) |
|---|---|---|
| PHP default | 8.2 | 8.4 |
| Python default | 3.11 | 3.13 |
| Web server | Apache 2.4 + matching PHP-FPM | Apache 2.4 + matching PHP-FPM |
| Database | Existing MySQL/Percona 8.0 or 8.4 preferred | Same |
| Optional fresh DB | Debian MariaDB (experimental, not validated) | Same |

Base APT packages: `apache2 ca-certificates curl openssl php8.2-cli php8.2-fpm php8.2-mysql php8.2-curl php8.2-common python3` on Debian 12; substitute `8.4` on Debian 13. A compatible existing PHP 8.2/8.3/8.4 CLI is preferred if the same version FPM and extensions are available from configured APT repositories. Required extensions: PDO MySQL, cURL, sodium, OpenSSL, Argon2id support. CLI tools use POSIX and optionally pcntl (signal handling). An existing database needs a matching `mysql` client and local root socket login. On an empty test host only, the installer may explicitly install `default-mysql-server default-mysql-client` (MariaDB; compatibility unverified). Do not replace a working MySQL/Percona installation. Configure InnoDB as default engine. No third-party APT repository is added; no blanket `apt upgrade` is run. APT package updates may restart shared services.

Optional HAP: `python3-venv avahi-utils`, pinned `aiohomekit==3.2.20` in a private virtualenv. Requires bridge reachability, mDNS/UDP 5353 on appropriate local segments, and allowed HAP TCP connections; no internet port forwarding. Optional passkeys: `composer unzip phpX.Y-mbstring phpX.Y-xml`, PHP OpenSSL, pinned `lbuchs/webauthn` 2.2.0 with source ref verification and Composer audit. Network access to Debian repositories, PyPI (HAP), Composer repositories (passkeys), and Tado HTTPS API (cloud provider) as applicable. Optional dependency installs may fail if wheels or audited dependencies are unavailable; do not bypass their checks.

## 2. Fresh installation (root terminal)

Download the versioned release archive and SHA256 file to a trusted directory. Verify the checksum against a trusted copy; a checksum alone does not authenticate a publisher. Extract only a verified release; the archive should contain one release directory, regular files and directories only. Do not execute untrusted packages as root.

```bash
sha256sum -c climate-gateway-v0.5.28-dev.sha256
tar --no-same-owner -xzf climate-gateway-v0.5.28-dev.tar.gz
cd climate-gateway_v0.5.28-dev
sudo ./install.sh --install
# Or explicitly include optional integrations:
# sudo ./install.sh --install --with-hap --with-passkeys
```

Run from an interactive root terminal (`sudo -i` or `su -`). Prompts: permanent DNS hostname, new database and database user names, optional local MariaDB installation if no DB exists, existing certificate/fullchain and private key paths (or a self-signed development certificate), installation confirmation, initial admin email and password twice. Minimum password length 14 bytes, maximum 1024. Store the generated integration API key securely when displayed once; never paste it into URLs, logs or tickets. No default administrator password. The installer refuses an existing installation, database, DB user, config, application state or conflicting named Apache/systemd files. If a partial install fails, stop and inspect before continuing; it never destroys data automatically.

The installer checks dependencies, creates a dedicated database/user (schema-only privileges SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES), generates a random DB password and Tado encryption key, initializes migrations 001–015 in order, validates schema and creates one tenant and administrator. It installs versioned sources and stable symlinks, sets up a named Apache HTTPS vhost and monitor timer, and validates the named HTTPS API endpoint against the chosen certificate. Optional HAP and passkey components are explicitly selected. Physical heating control and passkeys are OFF on fresh installs; enable intentionally after validation. The installer does not change existing deployments or certificate renewal configuration. A fresh schema initialization is nontransactional DDL: if it fails midway, do not rerun it on a nonempty database.

## 3. Files, permissions and Apache

Fresh default layout:

```text
/var/www/climate-gateway/climate-gateway_v0.5.28-dev/
/var/www/climate-gateway/climate-gateway -> climate-gateway_v0.5.28-dev
/var/www/climate-gateway/public -> climate-gateway_v0.5.28-dev/public
/etc/climate-gateway/config.php                 root:www-data 0640
/etc/climate-gateway/tado.key                   root:www-data 0640
/etc/climate-gateway/tls/fullchain.pem           private TLS directory
/etc/climate-gateway/tls/server.key              root only 0600
/etc/apache2/sites-available/climate-gateway.conf
/var/lib/climate-gateway/                        private HAP/passkey state
```

Release directories root:www-data mode 2750, regular files 0640, install.sh/migrate.sh 0750. Apache DocumentRoot must be `.../public`, not the application root. Never expose config, bin, tools, migrations, tests, dependencies or backups. `Options -Indexes +FollowSymLinks`, `AllowOverride None`, `CGIPassAuth On`, `DirectoryIndex index.php`, rewrite only non-existing files/directories to `index.php`; named PHP-FPM socket `/run/php/php8.2-fpm.sock` or `/run/php/php8.4-fpm.sock`. Required modules ssl, rewrite, headers, proxy_fcgi, setenvif, mime. Static `/manifest.webmanifest` must use `application/manifest+json` or `application/json`, `/pwa.js` and `/sw.js` JavaScript, and `/icons/*.png` image/png. Headers deny framing, nosniff, no referrer and disable camera/microphone/geolocation. The application adds its own CSP. Existing sites are not disabled. Check for duplicate hostnames and wildcard vhosts with `apache2ctl -S`; if another site wins, resolve manually before opening access. The bundled self-signed certificate is development-only; browser trust is not established by installation.

## 4. DNS and trusted HTTPS

Choose a stable DNS hostname you own (example `climate.example.org`). Configure a local A record in your router/DNS server pointing to the private server IP. Clients must use that resolver (VPN and encrypted DNS can override it). For a public CA certificate, use DNS validation with a public TXT/CNAME record; the application does not need a public A record or inbound port forwarding. Generate your private key locally, then a CSR for the exact hostname; never send the key to a provider. Install the leaf certificate followed by the required intermediate certificates in fullchain.pem. A private CA is also possible when clients explicitly trust it; never accept certificate warnings as a normal setup. For an existing installation, update only its dedicated Apache SSL vhost; preserve IP-based integrations if needed. Validate `apache2ctl configtest` before `systemctl reload apache2`.

```bash
curl -I https://climate.example.org/
openssl s_client -connect climate.example.org:443 -servername climate.example.org -verify_hostname climate.example.org -verify_return_error </dev/null
curl -I https://climate.example.org/manifest.webmanifest
curl -I https://climate.example.org/sw.js
```

Expect HTTP 200 and `Verify return code: 0 (ok)` with a trusted certificate. Monitor the installed certificate's actual expiry (`openssl x509 -in /path/to/fullchain.pem -noout -dates`), which can be shorter than a purchased subscription. Renew/reissue and reload Apache before expiry. Self-signed installer smoke tests use explicit `--cacert`; do not use `curl -k` for normal integration traffic. Restrict LAN/VPN access using firewall rules; local DNS alone is not access control.

## 5. Existing installations and upgrades

Do NOT run `--install` on an existing instance. Back up the DB, `/etc/climate-gateway`, HAP pairings and certificate/private key files securely. Keep configuration and data outside version directories. For v0.5.26 -> v0.5.28 migration 015 is required. No package changes are required. Use the existing controlled deployment script (revision 28 required; see UPGRADE-0.5.28.md). Earlier schema versions require backup, traffic isolation, stopping timers, ensuring oneshot services inactive and sequential migrations. Never rerun bin/setup.php against an existing DB. Do not restart shared Apache/PHP/MySQL unnecessarily.

`./install.sh --check` runs dependency/source tests without APT or DB changes. `--update-dependencies` shows the exact package list and requires confirmation; use only during a maintenance window. `--repair` is intentionally diagnostic-only: verifies dependencies, schema, readable private files, Apache config and monitor status; it does not recreate or overwrite anything. `--upgrade` is a legacy explicit schema-only operation requiring confirmation; use the controlled release upgrader instead. Optional packages are selected via `--with-hap`/`--with-passkeys`; adding optional services to an existing deployment requires following the optional component instructions (not running the fresh installer).

## 6. Initial use and PWA

Open the HTTPS hostname in your browser. Sign in with administrator email/password or the integration API key. Verify account permissions (Advanced mode restricted to admin), add Tado Cloud accounts in the web interface, complete OAuth device flow, and inspect home/zone inventory and monitor freshness. Configure only desired homes and control policies. Turn physical control on only after checking room mappings and safety limits (`physical_control.enabled` in private config). API compatibility and CoCoS integration must be tested separately using the existing bearer key.

Android installation and browser authentication are not yet verified on a real device. On Android Chrome open the same trusted hostname and select Install app (or the Chrome menu); on iOS Safari use Add to Home Screen. The Install app dialog shows secure-context, service-worker and browser-prompt status. A missing prompt alone is not proof of failure. Check `window.isSecureContext` in developer tools, Application > Manifest and Service Workers. Remembered login uses secure server-side sessions; sign out on shared devices. The app does not cache private API data or control heating offline. Passkeys require a canonical trusted HTTPS DNS hostname, not a bare IP in this implementation. See private `docs/PASSKEYS.md` for install/audit of the dependency; then set `passkeys.enabled` true with exact `origin` in config. Test registration, sign-in, removal and disabled-user behavior on the actual device before use. Password/API login remains available.

## 7. Monitoring and optional HAP

```bash
systemctl status climate-gateway-monitor.timer --no-pager
systemctl list-timers 'climate-gateway*' --all
journalctl -u climate-gateway-monitor.service -n 100 --no-pager
systemctl status climate-gateway-hap.service --no-pager
systemctl status climate-gateway-hap-monitor.timer --no-pager
journalctl -u climate-gateway-hap.service -n 100 --no-pager
```

HAP service is optional, uses a Unix socket `/run/climate-gateway-hap/control.sock`, runs as www-data and stores private pairings in `/var/lib/climate-gateway/hap/` (0700). No reset of a bridge is needed for routine upgrades. Use the web interface to commission and verify each bridge. On an existing legacy deployment, use its upgrade helper `--with-hap` or consult `services/hap/README.md`; ensure systemd paths match the actual installation. Confirm cloud and local measurements and freshness before enabling control.

## 8. Administrator password recovery (private CLI)

```bash
cd /var/www/climate-gateway/climate-gateway
sudo php bin/tools/reset-password.php
```

For an existing deployment use its own active release path. The root-only interactive tool lists enabled administrator accounts, prompts for confirmation and a new password twice with terminal echo disabled (14–1024 bytes, retry on invalid length or mismatch), and performs a transactional reset. It invalidates the selected account's browser sessions and passkeys/challenges but leaves integration API keys, providers, devices and monitoring data unchanged. No password on command line; no default password. Do not use setup to reset an account. If there are no enabled admins, stop and recover through a trusted DBA/backup; do not promote accounts blindly.

## 9. Backups and failure recovery

Use `mysqldump --single-transaction` with appropriate database credentials in a root-only option file (no password arguments), plus private configuration, Tado key, HAP pairings, passkey dependency lock and certificate files; store encrypted backups away from web root. Validate restores on an isolated system. Preserve the Tado key or stored provider tokens cannot be decrypted. For schema failure, inspect logs and schema; restore from backup only with an explicit maintenance plan. A fresh installer failure does not roll back APT, DDL, files or service changes; leave data intact and manually review the exact failure. Do not delete the database or config blindly. Use `apache2ctl -S`, `apache2ctl configtest`, PHP-FPM and monitor logs, `./migrate.sh --check`, and `./install.sh --repair` to diagnose. Check permissions with `runuser -u www-data -- test -r /etc/climate-gateway/config.php`. No support for automatically repairing arbitrary partial installations is claimed.

## 10. Release acceptance

Verify a fresh VM installation on both Debian releases, SQL schema and admin creation, trusted TLS, browser login, API health, monitor timer, password recovery (including session/passkey revocation and unchanged API keys), optional HAP commissioning, real passkeys and PWA installation on Android/iOS. Check that private files return no content over HTTP and verify existing integrations after upgrade. Password login, PWA installation and passkeys are outstanding acceptance items, not verified functionality on the target server. The release includes the versioned public installation manual `/INSTALL.html`; future releases must update it, the private Markdown source and this checklist whenever dependencies, schema or installation settings change. See the release test report for what was actually tested. This is not a production security certification.


## Independent topology

After migration 015, open Advanced mode → Topology. See [TOPOLOGY.md](TOPOLOGY.md) for shared installations and measurement assignments, local HAP discovery, and explicit import from recent history. No physical control is enabled by topology assignments. The existing dashboard and devices view still use legacy provider inventory; validate those separately.
