# Climate Gateway 0.3.0-dev
Generic PHP/Percona simulator foundation, not a production release. See docs/INSTALL.md, USER_GUIDE.md and API_GUIDE.md. No personal installation data included. Provider interface is an initial seam, not yet a full contract. Planned: live legacy OAuth, Matter controller, hybrid routing, full tenant administration, session authentication, rate limiting, audit logs, history, OpenAPI, PWA, automated installer and Debian integration tests. License pending owner approval (Apache-2.0 proposed). Do not expose this preview publicly.

URL auto-connect is available; see docs/USER_GUIDE.md. No database migration is needed when upgrading from 0.1.0-dev.

Version 0.1.2-dev hides the authentication form after connection and restores it on disconnect or failed connection. The footer and health endpoint report the release version. No migration required.

Current release: see docs/CHANGELOG.md, docs/UPGRADE-0.3.0.md and docs/DEVELOPER_GUIDE.md.
