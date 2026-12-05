# Climate Gateway 0.5.26-dev

Development preview; not a production release. PHP climate monitoring and control gateway. See [installation and administration](docs/INSTALL.md), [public installation manual](public/INSTALL.html), [upgrade instructions](docs/UPGRADE-0.5.26.md), [user guide](docs/USER_GUIDE.md) and [API guide](docs/API_GUIDE.md).

This release adds an interactive fresh installer for Debian 12/13, private administrator password recovery, a versioned installation manual, and PWA diagnostics. No new schema migration or changes to the heating algorithms or existing bearer API. Existing installations must use their controlled upgrader, not the fresh installer. Fresh installations disable physical control and passkeys by default. Existing configurations remain unchanged. No hardcoded administrator credentials.

**Acceptance pending:** clean installs on both Debian versions, actual database password recovery and password login, Android/iOS PWA installation and remembered login, real passkeys and CoCoS integration regression tests. Do not expose this preview directly to the internet. See the release test report for scope and limitations.

The manual, private tools and release acceptance checklist must be maintained for every subsequent release. Shelly integration is scheduled for 0.5.27 after acceptance testing.
