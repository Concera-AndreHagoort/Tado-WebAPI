# Upgrade to 0.5.8-dev

Use climate-gateway-upgrade revision 13 with the release archive and SHA256 companion (`./climate-gateway-upgrade --auto`). No schema or configuration changes. Verify home_id and home_name for nested and flat zone/device reads, including identical room names in separate homes. Existing forecasts and all other fields remain unchanged.
