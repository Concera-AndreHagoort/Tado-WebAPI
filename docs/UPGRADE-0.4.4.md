# Upgrade to 0.4.4-dev

From 0.4.3-dev, use the existing revision 6 upgrade utility. No new migrations or configuration changes. Back up as usual. Migration 008 must already be present. Existing device read-only and zone authorization policies remain unchanged.

Successful authenticated modifying WebApp API requests now refresh local cached inventory, provider status and visible popup/report/audit data. The selected tab is retained. The five-second inventory poll also refreshes changed room/device details without overwriting pending thermostat edits. No extra cloud discovery is triggered by this synchronization. Changes made by separate API clients become visible through existing polling or a subsequent local refresh; there is no cross-client push notification. Provider monitoring still determines freshness of external provider changes.

Acceptance: change a room setpoint, mode, or tolerance; verify updated values in the popup and overview without reopening. Repeat using the API explorer. Check audit and trend tabs, device read-only status, rapid clicks, failed/unconfirmed commands and sign-out during a refresh. Verify no extra upstream requests from local synchronization. Timer duration is displayed from the cached provider response when supplied; the existing default remains when unavailable, and timer duration verification is not added in this release.
