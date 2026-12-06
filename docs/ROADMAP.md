# Climate Gateway roadmap

0.5.0-dev was accepted by the user except for the live shared-home duplicate scenario, which could not be tested. 0.5.1-dev was accepted by the user. 0.5.2-dev failed visual acceptance. 0.5.3-dev corrects the design and adds conditional forecasts.

The original roadmap remains the source of long-term objectives. The new architecture phase moves the advanced analytics phase forward by one minor-version series. No planned capabilities are removed.

| Release | Scope |
|---|---|
| 0.5.0 | Multi-home and multi-account architecture, visibility preferences, unified audit |
| 0.5.1 | Provider-scoped home visibility, atomic preference updates, shared-home discovery fix |
| 0.5.x follow-up | Advanced provider synchronization, quota detection, adaptive polling, Retry-After (still planned) |
| 0.5.2 | Device grouping spacing, redesigned editable thermostat, 0.1°C setpoints, audit markers and event details in Trend |
| 0.5.3 | Approved compact thermostat layout and 1-4 hour conditional temperature forecasts |
| 0.5.4 | Unified Trend, Performance, Configuration and Audit visual design |
| Future 0.5.x | Tado X / Matter feasibility (deferred) |
| 0.5.5 | Unified main-page visual design; accepted by user |
| 0.5.6 | Stabilization and device-room relationships |
| 0.5.7 | Heating demand waves, derived API levels and historical demand series |
| 0.5.8 | Consistent home metadata in nested and flat inventory reads |
| 0.5.9 | Browser session request security compatibility |
| 0.5.12 | Provider operational health, diagnostics and management dialogs |
| 0.5.13 | Per-provider pause/resume without disconnecting |
| 0.5.11 | Monitoring failure isolation and diagnostics |
| 0.5.10 | API-only conditional heating demand forecasts |
| 0.6.x | Advanced analytics: TIR, PID-like KPIs, availability, relationships, trends, diagnostics, reporting |
| 0.7.x | Multi-user and multi-tenant administration, granular permissions, named API clients |
| 0.8.x | Tado X, Matter/Thread, local-first and hybrid provider integration |
| 0.9.x | Installer, migrations, backup/recovery, retention, system administration, HTTPS, security, interoperability, reliability and documentation |
| 1.0.0 | First stable open-source production-ready release |

Future patch assignments remain proposals. Original acceptance criteria and postponed feature requirements are retained.

| 0.5.14 | Experimental HAP commissioning; full hybrid monitoring pending |


## Multi-provider climate intelligence phase

| Release | Scope |
|---|---|
| 0.5.24 | Provider-neutral measurement channels and room assignments (implemented; live migration pending) |
| 0.5.25 | Installable mobile PWA and remembered browser login |
| 0.5.26 | Installer, installation manual, password recovery and authentication/PWA acceptance |
| 0.5.27 | Inventory resilience (combined into 0.5.28; no separate release available) |
| 0.5.28 | Independent topology, shared installations, many-to-many measurements, historical import and standalone HAP discovery |
| 0.5.29 | Production/beta isolation, discovery protection, independent local devices and topology audit |
| Later release | Shelly local communication: RPC, MQTT, BLE gateway, temperature/humidity/power; deferred until deployment acceptance |
| 0.5.30 | Weather history, forecasts and directional solar radiation |
| 0.5.31 | ClimateControl: room and floor comfort, per-room settings, current and predicted demand |
| 0.5.32 | HeatingControl: aggregate current and future demand, advisory water-temperature recommendations |
| 0.5.33 | Homey Energy Dongle / P1 DSMR energy provider |
| 0.5.34 | EnergyAnalysis and energy dashboard |
| 0.5.35 | Heat recovery performance and heating recommendations |
| 0.6.0 | Integrated multi-provider climate intelligence milestone |

CoCoS remains responsible for heating and ventilation execution. The WTW (parallel heat recovery source with variable fan speed), Intergas Xtreme boiler, P1 meter and Shelly WTW power measurement inform future analysis. OpenTherm hardware and command execution belong to a separate future OpenTherm API project, not Climate Gateway. Existing long-term objectives remain planned.

## Development workflow

0.5.44-dev: automate test, release and validation workflow; maintain stable rules and one changelog. Future work: finish manual HAP mapping and measurement fallback, integrate forecast/energy data into heating analytics, validate live provider and migration behavior. Historical patch assignments above are proposals, not the current release history; see CHANGELOG.md for implemented features.

## Current room-control and provider milestones

- 0.5.45.x: physical-room demand API, room control, Shelly synchronization and room UI/save-feedback hotfixes.
- 0.5.46: editable HTTP mappings, weather semantics and Homey P1 diagnostics/refresh; hardware validation pending.
- 0.5.47: unified Device Management, compact device tiles and provider-independent filtering; beta acceptance pending.
