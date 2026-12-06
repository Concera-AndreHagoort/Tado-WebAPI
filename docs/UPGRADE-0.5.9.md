# Upgrade to 0.5.9-dev

Use upgrade revision 13 and `./climate-gateway-upgrade --auto`. No database or configuration changes. Test a fresh login using the key field or `app.html#api_key=...`, sign out, and reconnect. If 403 persists, inspect Origin, Host, HTTPS and presence (not value) of Authorization and X-Climate-CSRF. Do not relax the origin guard. Rotate any key previously exposed in query strings or logs.
