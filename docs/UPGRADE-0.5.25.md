# Upgrade to 0.5.25-dev

Use upgrade revision 24 after successfully applying 0.5.24 / migration 014. No new schema migration or dependencies. `./climate-gateway-upgrade --auto --debug` can be used for a schema-compatible deployment. If 0.5.24 has not been installed, apply that release and migration first; revision 24 deliberately recognizes only specific pending migration targets. Verify existing login and API health after activation.

The existing HTTPS virtual host must serve `/manifest.webmanifest`, `/icons/*.png`, `/pwa.js` and `/sw.js` from public/ (rather than routing them to PHP), with valid MIME types (`application/manifest+json` or `application/json`, `image/png`, JavaScript). The service worker requires a trustworthy origin. The application is still served at `/`; the manifest start URL contains no credential. If Apache uses a custom asset allowlist, extend it accordingly. No Apache configuration is changed automatically.

Android: refresh the page, open the mobile menu and choose Install app, or use Chrome's menu. Keep the remembered-login option checked for your personal device and sign in once. If installation is offered only as a link, verify certificate trust, manifest and browser support. Sign out to revoke a session. No private API cache or offline heating control is added.
