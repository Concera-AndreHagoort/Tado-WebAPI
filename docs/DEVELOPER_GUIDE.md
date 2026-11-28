# Developer guide

- `public/index.php`: authenticated REST routing, tenant scope and role checks.
- `src/Core.php`: PDO connection, API key generation and simulator.
- `src/ProviderConfig.php`: validates provider settings.
- `src/Tado.php`: device authorization, encrypted token persistence, refresh, quota, discovery and tenant lock.
- `public/app.js`, `app.html`, `style.css`: browser UI; API key held in memory after URL extraction.
- `bin/`: setup and schema compatibility checks. Setup is not an upgrade operation.

Run `php tests/simulator.php`, `php tests/config.php`, `node --check public/app.js` and `bash -n install.sh migrate.sh` before release. Run `php -l` on every PHP file. On a configured test server also check authenticated health, provider status, cached and forced discovery, token renewal, unauthorized access and simulator controls. Never include real credentials in test fixtures. The current schema checker does not apply migrations or verify every constraint.
