# Upgrade 0.3.3-dev (monitoring foundation)

Stop any existing monitoring timer before changing releases. Back up the database and configuration before applying the additive migration. Run the following from httpdocs after extracting the verified archive. Do not run setup.php.

```sh
umask 077
mysqldump -u root -p --single-transaction tado_gateway_chatgpt > /root/climate-gateway-before-0.3.3.sql
mysql -u root -p tado_gateway_chatgpt < climate-gateway_v0.3.3-dev/migrations/003.sql
./climate-gateway-upgrade
```

Select 0.3.3-dev. The existing script checks the schema, but does not apply migrations. Existing runtime CRUD grants on the database should cover the new table. After activation, run all tests:

```sh
for test in climate-gateway_v0.3.3-dev/tests/*.php; do php "$test" || break; done
sudo -u www-data php climate-gateway_v0.3.3-dev/bin/monitor.php
```

If successful, install the supplied units (paths match this installation; adapt on other servers):

```sh
install -m 644 climate-gateway_v0.3.3-dev/systemd/* /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now climate-gateway-monitor.timer
systemctl list-timers climate-gateway-monitor.timer
journalctl -u climate-gateway-monitor.service -n 30 --no-pager
```

The timer runs every minute; the existing provider refresh interval and daily local quota still apply. Full discovery uses four cloud requests per cycle for one home (up to 5760/day). Verify the upstream quota before enabling. To change cadence, use a systemd timer override and adjust provider minimum_refresh_interval. Failed or cached refreshes do not create observations. Manual fresh refreshes also record history. History is not backfilled. No automatic retention is implemented; monitor database size. The metric helper is tested but not yet exposed in the UI or API. Stop and disable the timer before downgrading; retain the additive table and backup. The previous release does not write history.
