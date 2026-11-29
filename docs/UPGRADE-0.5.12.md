# Upgrade to 0.5.12-dev

Use upgrade revision 16. No schema migration is required from 0.5.11. Preserve existing credentials, monitoring history, configuration and systemd customizations. Provider health is additive to existing API responses; room control, forecast and heating algorithms are unchanged.

Detailed cross-process failure diagnostics and repeated-log suppression use the same private systemd `StateDirectory=climate-gateway-monitor`, `StateDirectoryMode=0700` introduced in 0.5.11. On standard installs both PHP-FPM and the monitoring unit run as www-data and share `/var/lib/climate-gateway-monitor`. Existing installations should retain that drop-in. If the directory cannot be accessed by PHP-FPM or the monitoring unit, quota and stale-cache health remain available, but precise historical failure reasons and cooldown timestamps may be absent. Do not loosen the directory permissions to expose it publicly. An earlier exhausted quota without a recorded reason cannot retrospectively be identified as a cloud HTTP 429.

Reauthorization keeps the old token until successful replacement; no automatic disconnect is performed. Live authorization with real Tado credentials must be verified by the operator.
