# Upgrade to 0.5.10-dev

Use upgrade revision 15 with the release archive and SHA256 companion: `./climate-gateway-upgrade --auto --debug`. No schema or configuration changes. Verify the running version using `/api/v1/system/health`, then inspect `temperature_forecast.hours` on `/api/v1/zones/{id}` using Bearer authentication. Confirm the four entries contain `heating_demand`, with null when unavailable. Existing UI, measured demand and control are unchanged. Keep external heating algorithms unchanged until the estimates have been validated against real observations.
