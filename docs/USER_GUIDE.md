# User guide
Open the HTTPS site, enter the API key and select Connect. The demo room displays a simulated reading. Plus/minus changes the target; Off and Schedule change simulated modes. No physical device is controlled. API Explorer executes read-only sample requests. The key stays in page memory and is cleared on reload. Do not share it. There is no live provider, login UI, history or PWA yet.

## URL auto-connect
Use `/app.html#api_key=YOUR_API_KEY` (recommended) or `/app.html?api_key=YOUR_API_KEY` (development compatibility only). The key is removed from the address bar and sent in the Authorization header for API requests. Query parameters can already be recorded in access logs; fragments can still be exposed in bookmarks, clipboard or browser history. Treat links as passwords. No persistent browser storage is used. Disconnect clears the in-memory key. Reload using the original credential-bearing link to reconnect.

## Audit (0.4.1-dev)

Switch to Advanced mode using an administrator or operator account, then choose
Audit in navigation (on mobile, open the hamburger menu). Filter by period,
origin, action or outcome; use Load more for older records. Open a room or device
and choose Audit to see its own events and, for devices, associated room events.
A command's request, result and observed confirmation are separate records linked
by command ID. External actor and IP are unknown unless supported by trustworthy
evidence. No audit tab is shown in user mode. Provider discovery time and quota
information are on Providers, not the normal dashboard. New audit history starts
at 0.4.1; older historical measurements and legacy audit records are preserved.

From 0.4.2, each audit record is a compact line with local date/time, a readable change description and originator. Click or press Enter on a line to expand technical details. Long lines may be shortened on narrow screens; expanded details show the full text.

### Provider management and health (0.5.12)

The Providers page displays operational status independently from stored authorization, failure reasons, daily budget and retry information where known. The Dashboard warns about unavailable connected providers; affected home groups show possible stale data. Manage or Add provider opens a compact dialog. Rename, authorize or reauthorize inside it; follow the provider's external authorization link and then Check authorization. Closing the dialog does not disconnect the provider. The Disconnect action requires confirmation in the dialog. Refresh remains a card action and is disabled for exhausted quotas. Hidden homes continue to be monitored. Background provider failures never automatically open a modal.

### Temporarily pause a provider (0.5.13)

Use **Disable** on the provider card or switch off **Provider enabled** in its management popup. The provider stays authorized; its monitoring, manual cloud refresh and physical control are paused. Historical data and cached readings remain available and are marked stale. This does not turn off heating equipment or change existing Tado schedules. Use **Enable** (or switch the toggle on) to resume. Authorization is only needed again if the stored credentials have expired or been revoked. Disconnect remains a separate, explicit action.

### External measurement channels (0.5.24)
Administrators can use Advanced mode > Devices > Measurement channels to register external sensor channels and assign their measurement functions to existing rooms. See [MEASUREMENTS.md](MEASUREMENTS.md). Registered channels do not automatically receive values until a trusted integration posts samples. Additional room measurements are shown in room detail. Existing thermostat control remains unchanged.
