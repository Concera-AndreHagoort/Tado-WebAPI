# Upgrade to 0.5.6-dev

Use climate-gateway-upgrade revision 13 with the release archive and SHA256 companion (`./climate-gateway-upgrade --auto`). Migrations 001–009 and configuration remain unchanged. Device read responses gain additive `zones` and `room_name` fields. Verify device card room names against Tado and confirm unknown associations remain absent. Existing layouts and control permissions are unchanged.
