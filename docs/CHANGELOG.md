# v0.5.55-dev

- Align Providers and API Explorer with the full shared page width used by Notifications and Audit. Preserve existing responsive layout, card styling and controls. No schema change.

# v0.5.54-dev

- Shorten the device tile heating demand label; preserve provider provenance in tooltips and detail views. Group related notifications by verified provider and device identity, collapse outdated measurement lists, and nest redundant active measurement warnings under offline device alerts without losing their details or filterability. Add direct device popup links for authorized administrators. Retain severity indicators and session-scoped notification history. No schema change.

# v0.5.53-dev

- Device popup Notifications tab shows pending device issues and explicitly associated provider alerts. Offline, low battery and outdated measurements are deduplicated and updated on successful inventory reads. Outdated values use the existing warning palette, with age, source and reason on the value tooltip rather than visible age text.

- Dedicated Notifications page in normal and advanced mode; move dashboard and header operational messages into severity-ranked notifications, with matching clickable header and tab icons. Provider health updates deduplicate and resolve on recovery; severity, source and status filters; bounded resolved history for the authenticated browser session. Keep form-specific feedback and beta safety notice. No schema change.

# v0.5.52-dev

- Separate cloud heating demand provider timestamps from successful per-zone observations, including unchanged values; retain strict freshness and invalid-data guards.
- Reuse local HAP heating state for device status when fresh percentage demand is unavailable; never infer a percentage. Show age of last known readings and both timestamps in tooltips. Expose unmapped readable percentage characteristic metadata in restricted HAP raw diagnostics for physical bridge investigation.

# v0.5.51-dev

- Remove legacy provider heating zones and their overview counters from the Dashboard. Physical rooms remain the only climate tiles; provider inventory, diagnostics, device management and APIs remain available. No database changes.

# v0.5.50-dev

- Device Management uses two device tiles per row in the standard desktop view, a responsive full-width grid and one column on mobile. Reuse zone heating status glyphs at the bottom right, preserving connection and battery chips, existing measurement selection, colours, artwork, location tree and other pages. Stale or missing demand never appears as active heating; non-climate devices do not receive a heating indicator. No schema changes.

# v0.5.49-dev

- Visible room enable switch and five demand strategies; new rooms enabled with calculated demand. Preserve existing explicit disable settings and all physical-control restrictions.
- Device demand uses highest fresh numeric demand across unique, unambiguous assigned provider zones. Mixed strategies require both inputs. Missing data remains unavailable.
- Per-room temperature correction in 0.1°C steps, applied after aggregation with discreet nonzero indicator. Use corrected temperatures for demand, trends, forecast, performance and floor averages; keep original readings and prior samples unchanged.
- Continue disabled-room monitoring and diagnostic demand while excluding disabled rooms from effective regulation. Add regression and browser fixtures. No schema change.

# v0.5.48-dev

- Floor temperature and humidity averages, independent room inclusion settings, floor API and dashboard header summaries. Equal weighting of fresh room aggregates.
- Explain withheld room demand and expose a non-actuating estimate for disabled rooms with valid inputs; preserve the CoCoS safety contract.
- Device-specific temperature/setpoint/humidity, diagnostic demand, tolerance, uptime and performance history with the shared trend renderer. Additive migration 022; no synthetic historical backfill or new device control.
- Persistent Python P1 acquisition with local Unix socket, shared endpoint ownership across upgraded environments, bounded raw diagnostics, automatic reconnect and existing validated DSMR ingestion. Physical dongle acceptance remains required.

# v0.5.47.3-dev

- Shared room/zone tile source row and setpoint formatting; keep known setpoints visible without inventing calculated demand. Label actual room measurement provenance and configured manual fallback explicitly.
- Reuse the normal temperature control in Advanced Overview beside collapsible configuration groups; persist disclosure preferences per browser, user and environment. Prevent conflicting dial writes and unsaved configuration changes. No change to demand calculation, physical control authorization or schema.

# v0.5.47.2-dev

- Separate normal room Control/Trend popup from advanced room configuration; advanced opens directly for the selected room, with History including audit events and Performance in its own tab. Keep the approved settings/summary layout and shared controls.
- Dashboard edit mode with per-user/browser/environment room visibility, ordering within each floor, drag-and-drop and keyboard buttons, collapsible floors, and shared heating tile icons with truthful unknown demand. Presentation preferences do not change room regulation or API results.
- Compact room list by default with `?verbose=yes` for full data. Retain the three essential demand safety fields and use verbose in the frontend. No demand calculation or schema changes.
- Homey P1: close the WebSocket on failed polls as well as successful ones, expose control-frame and close diagnostics; silent streams remain a hardware acceptance blocker. No arbitrary timeout increase or parser bypass.

# v0.5.47.1-dev

- Advanced room workspace with grouped settings, location navigation, current measurements, source and thermostat controls, real history preview and separate advanced History with audit events. Retain the normal room Control and Trend popups without event overlays.
- Allow logical room setpoint changes independently of demand enablement; verify each selected Tado/Shelly target, retain local changes on unavailable targets, and permit explicit beta manual thermostat-setpoint testing without enabling CoCoS actuation. Schema 021 unchanged.

# v0.5.47-dev

- Merge Devices and Topology into Device Management with provider-independent online/offline/low-battery/unassigned counts, explicit unknown status, measurement channels, combined search and type/provider/assignment/connectivity filters, persisted provider collapse and full-width view. Reuse the physical inventory, drag-and-drop assignments and shared device popup; open Room control directly from a selected room.
- Compact device tiles retain model images, selected measurements, freshness, connectivity and low battery alerts. Technical identifiers, source paths and diagnostics move to the Overview. No changes to room demand, provider protocols, database schema or deployment settings.

# v0.5.46-dev

- HTTP provider Manage opens cached response mappings directly, with offline editing, explicit connection editing, typed weather readings (dew point and precipitation rate included), manual paths and transformation previews. Protect stored request secrets; preserve historical channels and invalidate retired interpretations. Expose configured role, active mapping and availability via the measurement-channel API.
- Homey P1: preserve bounded raw reception diagnostics even when parsing fails, distinguish silent WebSockets from invalid/incomplete or unsupported telegrams, improve streaming framing and support explicitly identified legacy DSMR 2/3 checksumless frames. Modern CRC checks remain mandatory. Manual refresh and raw data accessible from provider and device popups.
- Room demand algorithm and schema 021 unchanged. Weather data is available as typed inputs, not yet automatically incorporated into heating prediction. Physical Homey acceptance, live HTTP and DB verification remain outstanding.

# v0.5.45.3-dev

Room configuration: explicit saving, saved and failed feedback, retained edits on failure, unsaved-change confirmation, duplicate-submit protection and immediate room refresh. Keep physical synchronization status separate from local save confirmation. No API, schema or control changes.

# v0.5.45.2-dev

Share the existing Heating Zones CSS between physical room and zone tiles, including panel backgrounds, status colours and bars, spacing, typography and responsive layout. Add browser regression coverage comparing computed styles for all five states. Room demand and control behavior unchanged; schema remains 021.

# v0.5.45.1-dev

- Recognize enabled Shelly thermostat components from cached status; expose explicit room synchronization targets, with local identity and verification checks. Binary output stays distinct from numerical demand. Manual setpoints only; beta never writes. No change to relay or schedule configuration.
- Reuse the Heating Zones tile renderer and grid for physical rooms; place the independent synchronization selector near the room setpoint settings.
- Launcher 1.2.2 supports four-part hotfix versions. No migration; schema remains 021. Provider bugs remain planned for 0.5.46 and device tile simplification for 0.5.47.

# v0.5.45-dev

- Physical topology rooms are now the primary heating-control entities, with independent setpoints, modes, temperature limits, asymmetric tolerances, settling exclusion and configurable fresh measurement sources.
- Tenant-scoped room API and demand output for CoCoS, ordered reported thermostat demand, selected Tado zone synchronization, explicit production opt-in and fail-closed freshness.
- Reuse the existing thermostat control and trend/performance chart for room history, demand and prediction. New rooms are disabled until configured. Existing provider controls remain available for compatibility.
- Additive schema 021; provider bugs and device-tile simplification deferred to 0.5.46/0.5.47.

# v0.5.44-dev

- Maintenance release: automated non-live tests, targeted browser tests, version mirrors, full ZIP creation and checksum validation.
- Canonical manifest, stable documentation and permanent development rules; support full ZIP and existing flat Git source layouts.
- Optional launcher 1.2.1 publishes workflow files to Git when configured.
- No application behavior changes or schema migration; schema remains 020.

# v0.5.43-dev

- Capability-based primary device readings, user-selected order and persistent tenant-scoped configuration.
- Generic HTTP tile selection and solar irradiance quantity.
- Larger original product-style artwork and consistent device popup Overview.
- Homey P1 bounded polling, delayed/fragmented telegram handling, failure tracking and daily estimates where a suitable baseline exists.
- Read-only Shelly thermostat target detection.
- Additive migration 020; no reset or launcher update.

# v0.5.42-dev

- Generic HTTP API provider with GET/explicitly acknowledged POST, JSON/XML field mapping, numeric transformations, timestamps, forecast arrays and cached raw data.
- Provider-account device grouping with persistent collapse, device type filtering, search and locally bundled illustrations.
- Administrator-only cached raw-data tab across Cloud/HAP and local providers.
- Additive migration 019; no destructive migration or launcher update.

# v0.5.41-dev

- Add verified Tado Cloud / local HAP bridge association and an Internet Bridge Connections tab.
- Isolate new standalone HAP accessory identities by provider and bridge; legacy HAP associations migrate only after authenticated identity verification.
- Prefer fresh verified HAP temperature/humidity over unavailable or older Cloud measurements where the zone membership is unambiguous.
- Add locally bundled schematic device illustrations and guided provider setup.
- Additive schema 018. Generic HTTP provider planned separately.

# v0.5.40-dev

- Add read-only Homey Energy Dongle P1 and generic Shelly local API providers, channel history, configuration and topology integration.
- Add independent non-administrator HAP controller enrollment and explicit, risk-acknowledged unpairing.
- Add schema 017 for local provider settings; existing measurements and configuration are preserved.
- Hardware interoperability requires beta testing.

# v0.5.39-dev

- Increase action spacing and provider toolbar/card separation in both themes.
- Provision HAP runtime and start the target environment monitoring infrastructure during ordinary upgrades, without `--with-hap`.
- Verify and repair monitoring on exact same-version reruns without reinstalling or unnecessarily restarting healthy services.
- Improve HAP socket diagnostics. Existing pairings remain untouched; additional controller enrollment is not implemented.
- No database or launcher protocol changes.

# v0.5.38-dev

- Replace all native JavaScript alert, confirm and prompt call sites with one themed application dialog.
- Use the shared dialog for creation, duplication, destructive actions and topology write errors.
- Add native-dialog policy and browser regression tests.
- No database or launcher changes.

# v0.5.37-dev

- Remove vertical hierarchy connector lines from the Topology Locations tree in light and dark mode, on desktop and mobile. Preserve indentation, row styling, navigation and behavior.
- No database or launcher changes.

# v0.5.36-dev

- Dashboard provider home/floor groups can be expanded and collapsed by clicking the header or using a keyboard. All groups start expanded.
- Remember collapsed group IDs in localStorage per signed-in user and environment, retain on refresh, and leave new groups expanded. No changes to monitoring, visibility or physical topology.
- Return the authenticated user ID with the existing preferences response to scope browser-local state. No schema or launcher change.

# v0.5.35-dev

- Dedicated device Topology tab, shared across Devices and Topology entry points. Available locations tree collapsed by default; expand to add locations by drag-and-drop or plus. Individual links can be removed; duplicate links prevented.
- Responsive assignment grid, independent scroll panes, physical parent paths, existing global themes and mobile location panel.
- Remove physical location paths from device tiles. Provider identity and all assignment data remain unchanged.
- Distinct home/floor/room/device styles, hierarchy guides, secondary serial numbers and counts. Fixed creation toolbar with context-sensitive Home, Floor and Room actions. Shared labelled action styling and icons in topology and device assignment popup.
- No database or launcher changes.

# v0.5.34-dev

- Use the existing device details popup for Devices and all device entries in Topology, including HAP-only entries. Show and manage Linked topology in the Overview tab for advanced-mode administrators.
- Add independent viewport-bounded scroll panes and edge scrolling during pointer drags. On narrow screens the two panes remain stacked.
- Drop an unassigned device to create its first link. Drop an already assigned device onto another valid location to choose Assign (retain existing links), Move (replace one existing link), or Cancel. When dragging from a card with multiple links, choose the source for Move.
- Remove per-tile assignment selectors and separate Details buttons from the topology device lists. Keep the location-specific Add device option, and allow keyboard/touch assignment via the shared popup.
- Keep shared tile colours, physical devices, provider identity, history, bridge-only floor rules, revision checks and the existing audit model. No database or launcher change.

# v0.5.33-dev

- Restore the global theme palette for Devices and Topology cards in light and dark mode. Remove legacy fixed card colors and card-local theme overrides. Offline and low-battery states remain visible through status colors.
- Add regression checks comparing actual computed device card colors with the Dashboard, Providers, Audit and API Explorer. Retain all v0.5.32 functionality.
- No new database migration or launcher change.

# v0.5.32-dev

- Use pointer-based dragging with dedicated grips, hit-tested destinations, valid-target highlighting and viewport edge scrolling. Supports drag from device tiles and unassigned/assigned tree entries. Preserve keyboard and touch assignment selectors.
- Place Unassigned devices after all homes. Show readable device type, serial and full provider path in tiles and unassigned entries.
- Reuse the same device card layout, shared colors and model-specific icons in Devices and Topology.
- Allow provider-verified Internet Bridges at home, floor or room; ordinary devices and measurement channels still cannot be assigned directly to floors. Preserve existing assignments and history; no new SQL migration.
- Optional launcher 1.2.0: protected GitHub configuration under /etc/climate-control, automatic beta-only publication when configured, --no-publish, source-only publishing and preservation of repository license.

# v0.5.31-dev

- Physical HOME / FLOOR / ROOM editor: two panes, drag/drop, order, duplication, unassigned devices and shared device tiles.
- Preserve legacy topology and provider identities; use revision-checked transactional mutations and audit.
- Per-provider synchronization settings (migration 016), remaining budget display, and persistent upstream rate limit.
- Direct HAP bridge polling with observation counts; monitoring heartbeat and paused status hint.
- Normal beta-first upgrade from v0.5.30-dev revision 3; no reset.

# v0.5.30-dev

- Provide the same complete application version for production and beta.
- Support the separate, explicit fresh-start deployment workflow with empty databases and new credentials in both environments.
- Serve each environment's own PWA identity and name from the shared application source.
- Default physical heating control to disabled in example configuration; beta always denies physical control.

# v0.5.29-dev

- Reject Cloud discovery that loses populated homes or replaces usable inventory with empty results.
- Show local HAP accessories and per-bridge observations independently of Cloud inventory for administrators.
- Write topology changes and their audit records in the same transaction.
- Isolate environment paths, session cookies, API URLs, runtime state and database locks.

# v0.5.28-dev

- Independent tenant topology, additive migration 015, stable IDs and revision-checked administrator mutations.
- Homes, floors, rooms, zones, installations, devices; multi-consumer service and measurement assignments with scope inheritance and freshness fallback.
- Explicit current/historical Tado import and HAP-only discovery. Group imported homes as floors without losing provider identity. Advisory native readings, no control routing changes.
- Reject suspicious empty Cloud discovery replacing populated inventory; explain empty dashboard/visibility failures.
- Preserve v0.5.26 installer, private recovery tool, PWA diagnostics, versioned Debian 12/13 installation manual. Live acceptance outstanding.

# 0.5.26-dev

- Add an interactive fresh installer targeting Debian 12/13, with explicit dependency updates and read-only diagnostics.
- Add private root-only `bin/tools/reset-password.php`, with account selection, hidden confirmation, password validation retries and transactional credential revocation.
- Add public versioned installation manual and PWA secure-context/service-worker/install-prompt diagnostics.
- No new migration; existing configurations, provider integrations and API contracts remain unchanged.
- Live installer, password login, PWA installation and passkeys are NOT yet accepted. Shelly integration moves to 0.5.27.

# 0.5.25-dev

- Add an installable standalone PWA manifest, home-screen icons and browser installation controls.
- Add a network-only service worker with an offline message; never cache private API data or queue heating commands.
- Add an explicit remembered-login choice for API key, password and passkey browser login. Reuse server-managed Secure, HttpOnly, SameSite=Strict cookies; no persistent API keys in JavaScript storage.
- No database migration or heating/control changes from 0.5.24. Shelly integration moves to 0.5.26.

# 0.5.24-dev

- Add a tenant-scoped provider-neutral measurement channel catalog, role assignments and sample history (migration 014).
- Admin-only registration, assignment and authenticated sample ingestion; all authenticated roles may read tenant data.
- Resolve current measurements by priority and freshness, without replacing existing thermostat API fields or control algorithms.
- Add Devices / Measurement channels and additional measurements in room detail.
- Shelly discovery, direct polling, control-engine changes, weather and energy integrations remain subsequent releases.

# 0.5.23-dev

- Show battery indicators only for battery-powered devices.
- Group recent HAP sources, retain historical details, and remove misleading mismatch warning from tiles.
- Restrict advanced mode to administrators, preserve user mode for every role.
- Add password sign-in, user administration and own credential settings; preserve bearer API keys.
- Add optional WebAuthn passkeys, disabled until a trusted HTTPS hostname and pinned external library are provisioned and tested.
- Add migration 013.

# 0.5.22-dev

- Refine device tiles with aligned icons, bridge metadata chips and compact status indicators.
- No new database migration or control changes.

# 0.5.21-dev

- Configurable per-zone forecast and independent power demand settings.
- Historical calculated demand and immutable timestamped forecasts; trend overlays and horizon selection.
- Migration 012, upgrade revision 22.
- Advisory calculations only; no HAP-only forecast history or control changes.

# 0.5.20-dev

- Display Cloud home bridge and local HAP reporting bridges separately in Devices and device details.
- Report association differences without changing Cloud assignments or pairing. Include last known sources and observation times.
- Read physical bridge serial from original HAP accessory identity; prefer bridge display name in measurement popup.
- Preserve existing measurement selection and ambiguous-source fallback. No schema changes.

# 0.5.19-dev

- Permit removal of disconnected Cloud providers with cached inventory or expired authorization attempts. Protect active authorization, pending authorization, local pairings and the reserved default provider. Report specific refusal reasons.
- No database migration or HAP changes.

# 0.5.18-dev

- Persist Cloud/HAP provider type and bridge identity (migration 011).
- Reconcile existing bridge associations without physical re-pairing; reuse matching empty provider records.
- Remove unused providers; retain live authorization and pairing records.
- Show matched room names and firmware; expose fresh HAP measurements alongside existing zone data. Optional temperature/humidity preference.

# 0.5.17-dev

- One provider per new HAP bridge; scoped management and discovery deduplication.
- Independent scheduled local HAP reads, private snapshots, missing accessory retention and diagnostics.
- Match local readings with cached Cloud serials for display; no zone API merge.

# 0.5.16-dev (experimental commissioning)

- Collapsible provider rows with persistent expansion during refresh.
- Register newly paired IP accessories in the top-level controller before saving credentials.
- Show HAP provider associations and readable live measurements with normalized JSON.
- Automatically read accessories after pairing.

# 0.5.15-dev (experimental commissioning)

- Discovery-first Add provider popup; shared bridge cards, pairing form and read actions.
- Admin discovery before creating an account; commit new provider only after pairing.
- Recognize advertised IB serial names; register TCP and UDP HAP browsers.
- Revision 19 installer repairs Python environment permissions and checks readiness.
- No database migration or changes to Cloud inventory and control.

# 0.5.14-dev (experimental commissioning)

- Optional local HAP service and web-based discovery, pairing and accessory reads.
- Hide disabled provider health warnings outside provider management and audit.
- Cloud inventory, quota and control remain unchanged; data merging and communication strategies are pending.

# Changelog

## 0.5.13-dev
- Persistent per-provider pause/resume with stored authorization and history retained (migration 010).
- Pause blocks cloud refresh, authorization and physical control; cached inventory is explicitly stale and forecasts unavailable.
- Provider card action and management popup switch; enabled accounts preferred for shared homes.
- Upgrade revision 17 recognizes migration 010 and guards against unsafe downgrade.

## 0.5.12-dev
- Provider health is separate from stored authorization; display sanitized failure reasons, quota exhaustion, stale data and next eligible refresh.
- Provider management, add, reauthorization and disconnect confirmation move to compact dialogs. Admins can rename accounts.
- Persist sanitized diagnostics in the private monitoring state directory; suppress repeated identical monitoring messages.
- No database migration or heating control changes.

## 0.5.11-dev
- Isolate monitoring account failures; report safe failure reasons and partial results.
- Defer exhausted daily quotas and optionally back off failed accounts for five minutes using systemd StateDirectory.
- Preserve API, forecast, control and database schema.

## 0.5.10-dev
- Add conditional estimated heating demand (0-100%) to each of the four hourly temperature forecast entries.
- Document the proportional temperature deficit model and its limitations.
- No changes to measured demand, authentication, control, schema or UI design.

## 0.5.9-dev
- Use origin-only referrers for modifying browser requests, preserving strict server-side origin and CSRF checks.
- Restrict API fetches to same-origin and reject redirects. Keep no-referrer for reads and document navigation.
- No schema or visual changes.

## 0.5.8-dev
- Include home_id and home_name in nested zone and device objects as well as flat read endpoints. Preserve all existing fields, IDs, forecasts and hierarchy.
- No UI, configuration or schema changes.

## 0.5.7-dev
- Add approved three-wave heating demand indicators to Dashboard and Control.
- Add derived demand levels and labels, and provider measurement timestamp to zone read responses.
- Add optional historical heating demand series to Trend; no additional provider calls or migrations.

## 0.4.3-dev
- Enable authorized heating-zone control by default; optional global disable switch replaces the legacy allowlist.
- Device popups use a read-only Overview, Trend, Performance and Audit; device tolerance writes are rejected. Existing settings and history are preserved.
- No schema changes.

## 0.4.2-dev

- Compact expandable audit log lines in global, room and device views.
- Human-readable changes and tenant-scoped actor email when available.
- No database schema changes.

## 0.4.1-dev (development candidate)

- Add tenant-scoped advanced global and room/device audit views, filters and pagination.
- Record authenticated WebApp/API attribution, peer IP, command intent/result and tolerance/simulator changes.
- Detect normalized external heating-setting transitions and correlate unique verified commands.
- Move discovery metadata off the dashboard; retain diagnostics on Providers.
- Add migration 008, preserving existing migrations and history.
- Add audit unit and disposable-database integration tests; see test report for pending validation.

## 0.4.0-dev

- Selected-zone physical control, command audit and migration 007 (see UPGRADE-0.4.0.md).

## 0.2.3-dev

- Expanded PHP formatting and PHPDoc for provider, core and API methods.
- Formatted browser JavaScript, HTML and CSS; added JSDoc descriptions.
- Added developer and coding standards guides.
- Preserved existing SQL migration bytes and database schema.
- Updated frontend and backend version identifiers.
- Full coding standards certification and static analysis remain pending.

## 0.2.4-dev
- Fix endpoint option values and initialization.
- Persist theme preference and use OS default.
- Safe JSON highlighting and copy state.
- Upstream quota detection remains pending.

## 0.3.0-dev
- Read-only cached inventory endpoint and dashboard cards. No new database tables.

## 0.3.1-dev

Separate device view, hide simulator, local polling and dashboard refresh.

## 0.3.2-dev

Global sticky refresh and status; operational tile colours in both themes. Schema unchanged.

## 0.3.4-dev

- Tenant-scoped historical performance API and WebApp reporting page.
- Time-weighted availability and temperature range metrics, coverage and charts.
- Provider status polling and offline humidity suppression.
- Existing schema and monitoring timer retained.

## 0.3.6-dev

Added time-weighted regulation and observed connectivity reliability metrics. No schema changes.

## 0.3.7-dev
- Configurable low-target exclusion, shorter reporting periods, KPI cards and coverage warnings.

### 0.4.1-dev migration correction

- Explicit upgrade mode applies additive migration 008, checks existing schema first, and reports actionable failures. Check, status and dry-run remain read-only.

## 0.4.4-dev
- Centralized local frontend synchronization after successful modifying WebApp API requests.
- Refresh open room/device details, visible audit and performance data, and overview tiles without additional cloud discovery.
- Preserve pending thermostat edits and guard against stale inventory/tolerance reads.
- Project provider-reported overlay duration when available.
- No new database migrations.

## 0.4.5-dev
- Preserve last reported temperature and humidity in the dashboard and room popup regardless of measurement age; visually distinguish offline/unknown readings and show the measurement timestamp on hover.
- Include unchanged online readings in historical trends and eligible TIR intervals. Preserve observation-gap, missing/future timestamp, offline and inactive-heating exclusions.
- Replace simulator-only public zone routes with real tenant-scoped cached inventory, add zone/device detail and device list endpoints, and route zone setpoint/mode writes through the existing authorized, audited provider control implementation.
- Remove hidden simulator UI calls; keep simulator implementation and unit tests for development. No new schema or configuration requirements.
- Accept provider-qualified IDs in API Explorer and refresh the frontend after zone-specific API writes.

## 0.4.6-dev
- Retain omitted zone temperature and humidity from the previous successful cache, with original timestamps and explicit retained flags. Do not carry forward settings or connectivity.
- Exclude retained readings from historical temperature/humidity metrics until actually supplied again.
- Preserve the previous cache on incomplete discovery; mark aged provider synchronization in the dashboard.
- Stop API requests after upstream HTTP 429 for the current UTC budget day; reserve sufficient local quota before control and verification.
- Group correlated observed audit events under verified command results when both occur on the same page; poll visible first-page audit history locally.

## 0.5.0-dev (acceptance candidate)

- Multiple independently authorized Tado Gen1 connections per tenant, merged home inventory and stable zone IDs.
- Home visibility preferences stored per user in the database; all homes displayed together by default.
- Home-specific monitoring samples and combined historical reports; existing samples preserved.
- Centralized tolerance and device audit events, room/device relationships and legacy audit import.
- Migration 009 copies the existing account and adds new tables; no edits to migrations 001-008.
- Live database, browser, multi-account OAuth and provider failure/failover acceptance remain outstanding. See UPGRADE-0.5.0.md before activation.

## 0.5.1-dev

- Move home visibility from dashboard to Connected providers, scoped to the selected account.
- Save individual preferences immediately, preserving unrelated preferences and shared-home consistency.
- Allow non-admin users to manage their own visibility without provider administration privileges.
- Record a newly encountered shared home's membership before suppressing redundant discovery.
- Preserve all database migrations and historical identifiers.
- Provider quota detection, adaptive polling and Retry-After are deferred, not removed from roadmap.

## 0.5.2-dev

- Add spacing between device home groups.
- Retain the circular thermostat with directly editable central setpoint, live dial updates, compact control popup and 0.1°C increments in zone controls and public API validation.
- Display permission-scoped audit observation markers and expandable audit events in Trend; show the latest 100 events in the selected interval.
- Preserve existing authorization, verification and database schema.

## 0.5.3-dev

- Correct the control popup to the approved compact 460px design, including a central editable target, pencil, text tabs, round controls and accent-coloured status icons. Keep Performance and Configuration tabs, and wider analytical views.
- Add local, conditional room-temperature estimates for 1, 2, 3 and 4 hours; expose through zone JSON and performance reports. Show a toggleable dashed forecast beyond Now in Trend.
- Reuse local monitoring data; no new provider requests, automatic control or database migration.

## 0.5.4-dev

- Unified room and device analytical tabs with the approved compact Control design.
- Trend: compact periods, current readings, toggleable four-hour forecast summary and audit cards.
- Performance: time-in-range / availability arc, range breakdown and sampled temperature statistics; existing KPIs retained.
- Configuration: tolerance illustration, scope buttons and grouped settings.
- Audit: chronological activity cards with expandable original details, refresh and pagination.
- No API contract or database migration changes. Matter feasibility deferred.

## 0.5.5-dev
- Unified main navigation, dashboard and device cards, overview counts, provider cards, global audit cards and API Explorer.
- Existing detail popup design and backend behavior retained.

## 0.5.6-dev

- Stabilization following successful user acceptance of 0.5.5-dev.
- Project provider-reported device-to-zone membership into cached inventory and public device reads; display known room names on device cards, including multiple memberships.
- Add regression coverage for duplicate, missing, removed and cross-home membership and read-only device policy.
- Preserve approved main-page and popup designs; no schema migration or new provider requests.
