# Installation — developer preview
Not production ready. Use an isolated test server. Requires Debian 12/13, Apache, PHP 8.2+ with PDO MySQL and Argon2, and existing Percona. Run `bash install.sh` for preflight only. Create a dedicated database and least-privilege database user. Create `/etc/climate-gateway/config.php` outside the web root returning `['dsn'=>'mysql:host=localhost;dbname=climate;charset=utf8mb4','user'=>'climate','password'=>'YOUR_SECRET']`. Restrict permissions to the service account and administrator. Run `php bin/setup.php` interactively as a trusted administrator with database migration privileges. Save the displayed API key securely. Configure an isolated HTTPS Apache virtual host with DocumentRoot pointing to public/ and FallbackResource /index.php. Ensure Authorization headers reach PHP. Use a trusted certificate or import your private CA into client trust stores; never disable verification. Restrict access to a test network. No automated Apache changes are performed. Test GET /api/v1/system/health with the bearer key. Database and Apache deployment have not been tested in this build.

## Upgrade from 0.1.0-dev
Extract to a new versioned release directory and point the public symlink to its public directory. Keep existing configuration, database and API key. Do not run setup again.

## Upgrade to 0.1.2-dev
Extract alongside the existing release, switch the public symlink, and keep the database and configuration. Do not rerun setup.
