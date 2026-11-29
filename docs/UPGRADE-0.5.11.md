# Upgrade to 0.5.11-dev

Use upgrade revision 16. Direct upgrade from 0.5.9 or 0.5.10 requires no schema changes. Existing provider credentials, cache and API remain unchanged. A failed but stopped monitoring service is not a deployment blocker. The timer is drained and restored to its prior state. A bounded post-activation monitoring probe reports provider failures separately from API deployment health.

Quota deferral works with the existing installed unit. For persistent five-minute retry cooldown across timer invocations, enable the supplied systemd StateDirectory settings using an administrator drop-in:

```ini
[Service]
StateDirectory=climate-gateway-monitor
StateDirectoryMode=0700
```

Use `systemctl edit climate-gateway-monitor.service`, save the settings, then `systemctl daemon-reload`. The next scheduled invocation uses the private state directory. Existing custom units are not overwritten by the upgrade utility. Without this setting, generic provider failures are retried at the existing timer cadence; exhausted daily quotas are still skipped. A partial result exits 0; all connected accounts unavailable exits 1. Cached refresh responses count as successful operations, not new observations. Check `journalctl -u climate-gateway-monitor.service` and the provider status. Manual provider refresh is not subject to the monitoring-only cooldown.
