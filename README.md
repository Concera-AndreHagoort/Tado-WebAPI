# Climate Gateway 0.5.24-dev
PHP/Percona climate monitoring and control gateway, developer preview; not a production release. See docs/INSTALL.md, USER_GUIDE.md and API_GUIDE.md. No personal installation data included. Provider interface is an initial seam, not yet a full contract. Supported: tado Gen1 OAuth, cached inventory, monitoring, trends, performance, session authentication, quota controls, heating-zone physical control and audit. Planned: Matter controller, hybrid routing, full tenant administration, OpenAPI, PWA and automated installer. License pending owner approval (Apache-2.0 proposed). Do not expose this preview publicly.

URL auto-connect is available; see docs/USER_GUIDE.md. No database migration is needed when upgrading from 0.1.0-dev.

Version 0.1.2-dev hides the authentication form after connection and restores it on disconnect or failed connection. The footer and health endpoint report the release version. No migration required.

Current release: see docs/CHANGELOG.md, docs/UPGRADE-0.5.24.md and docs/DEVELOPER_GUIDE.md.

Current upgrade: docs/UPGRADE-0.5.24.md. Heating zones are controllable by authorized users by default; devices are read-only. Set `physical_control.enabled` to `false` before activation if physical control must remain disabled.

0.5.24 adds a provider-neutral measurement registry, room source selection and sample history. See docs/MEASUREMENTS.md. This release does not add a Shelly network driver or modify heating control.
