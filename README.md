# Climate Gateway 0.5.28-dev

Development preview; not a production release. PHP climate monitoring and control gateway. See [installation and administration](docs/INSTALL.md), [public installation manual](public/INSTALL.html), [upgrade instructions](docs/UPGRADE-0.5.28.md), [topology guide](docs/TOPOLOGY.md), [API guide](docs/API_GUIDE.md).

This release is based on 0.5.26-dev and introduces independent topology, shared measurement assignments, local HAP discovery, and explicit historical topology import. Migration 015 is additive. Existing provider inventory and CoCoS control routes remain unchanged except for rejecting destructive empty discovery responses. No physical control is enabled by topology assignments.

**Acceptance pending:** live migration and topology persistence, Tado inventory recovery, actual password login, Android/iOS PWA installation and remembered login, real passkeys, clean Debian 12/13 installs and CoCoS integration regression. The existing dashboard and devices view still use provider inventory; the independent topology is an advanced-mode preview.

Keep the installation manual and private tools versioned for every release. Shelly integration is scheduled for 0.5.29 after acceptance testing.
