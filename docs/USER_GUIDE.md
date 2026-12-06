# User guide

Open the gateway using a trusted HTTPS connection. Sign in with an API key, email and password, or a passkey when configured. Authorized controls may affect physical heating equipment. Use **Sign out** on a shared device.

## Install on your phone (0.5.25)

In Chrome on Android, open Climate Gateway using the same trusted HTTPS address you intend to use permanently. Open the app menu and select **Install app**, or use the browser menu and select Install app / Add to Home screen. Browser support varies; a browser may offer only a shortcut. On iPhone, use Safari's Share menu and Add to Home Screen. The PWA has a standalone window and an app icon. No app store download is necessary. A trusted HTTPS connection is essential; an untrusted/self-signed certificate or HTTP LAN address can prevent installation and secure login. Use a valid certificate for the exact hostname or IP address and trust its issuing CA on the device. Never bypass certificate warnings.

Keep **Keep me signed in on this device** checked on your personal phone. This uses a server-managed random session credential stored in a Secure, HttpOnly, SameSite=Strict cookie. The original API key is not stored in localStorage or the service worker cache. Default maximum session age is 30 days and inactivity timeout is 7 days; both are configurable server-side. Sign out revokes the browser session. Clearing cookies/site data, switching hostname or using another browser profile requires a new sign-in. Unchecking the option issues a session-only cookie; some browsers restore session cookies when reopening. The OS may also clear site data. A PWA installed from a different browser or profile can have separate storage.

Climate Gateway requires a connection to the gateway. No private API data is cached by the service worker and no commands are queued offline. An offline entry page shows a retry link. A trusted local HTTPS address can be used without exposing the server to the internet.

## URL auto-connect
Use `/app.html#api_key=YOUR_API_KEY` only when needed. The key is removed from the address bar and exchanged for a browser session; do not share credential-bearing links. Avoid query-string credentials because access logs may retain them. Prefer entering the API key directly in the login form. Never include a key in a home-screen link or manifest.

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
Administrators can use Advanced mode > Device Management > Measurement channels to register external sensor channels and assign their measurement functions to existing rooms. See [MEASUREMENTS.md](MEASUREMENTS.md). Registered channels do not automatically receive values until a trusted integration posts samples. Additional room measurements are shown in room detail. Existing thermostat control remains unchanged.

### Device Management (0.5.47)

In Advanced mode, Device Management combines the previous Devices and Topology pages. Status counts cover the unique physical inventory; unknown connectivity is reported separately. Use the locations tree to edit homes, floors and rooms, open Room control, and assign devices. All devices returns to the provider-grouped inventory. Search by name, model, serial or provider path; combine type, provider, assignment and connectivity filters. Expand/collapse provider groups independently of the locations tree. Full-width devices hides the tree until Show locations is selected. Drag-and-drop assignments, device popup, raw data, measurement channel configuration and selected primary readings remain available. Technical identifiers and connection diagnostics are in the device Overview, not the device tiles.
