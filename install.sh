#!/usr/bin/env bash
# Fresh installation only. Existing deployments use their upgrade utility.
set -Eeuo pipefail
umask 077
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
cd "$(dirname "$(readlink -f "$0")")"
SOURCE=$PWD
VERSION=0.5.26-dev
BASE=/var/www/climate-gateway
PRIVATE=/etc/climate-gateway
STATE=/var/lib/climate-gateway
SITE=/etc/apache2/sites-available/climate-gateway.conf
MODE=--install
MODE_SET=0
DEBUG=0
WITH_HAP=0
WITH_PASSKEYS=0
fail(){ printf 'ERROR: %s\n' "$*" >&2; exit 1; }
usage(){ cat <<'EOF'
Usage: ./install.sh [--install|--check|--repair|--update-dependencies|--upgrade|--help] [--with-hap] [--with-passkeys] [--debug]
--install              Interactive fresh installation; never overwrites an existing deployment.
--check                Read-only dependency and source tests (no APT, DB or service changes).
--repair               Check installed schema, permissions, Apache and service status; no automatic repair.
--update-dependencies  With confirmation, install/update only required OS packages.
--upgrade              Legacy explicit schema upgrade; back up and quiesce first.
--with-hap             Optional HAP service/dependencies on fresh install.
--with-passkeys        Install optional pinned WebAuthn dependency; enable only after testing.
--debug                Print extra diagnostics; never shell trace.
EOF
}
while (($#)); do case $1 in --install|--check|--repair|--update-dependencies|--upgrade|--help|-h) ((MODE_SET==0)) || fail "Specify only one mode."; MODE=$1; MODE_SET=1;; --debug) DEBUG=1;; --with-hap) WITH_HAP=1;; --with-passkeys) WITH_PASSKEYS=1;; *) fail 'Unknown option; use --help.';; esac; shift; done
case $MODE in --help|-h) usage; exit;; --check|--repair|--install|--update-dependencies|--upgrade) ;; *) fail 'Unknown mode; use --help.';; esac
if [[ $MODE == --check ]]; then
    for cmd in php apache2 mysql; do command -v "$cmd" >/dev/null || fail "Missing $cmd"; done
    php -r 'exit(PHP_VERSION_ID>=80200 && extension_loaded("pdo_mysql") && extension_loaded("curl") && extension_loaded("sodium") && extension_loaded("openssl") && defined("PASSWORD_ARGON2ID") ? 0 : 1);'
    find src public bin -name '*.php' -print0 | xargs -0 -n1 php -l
    for test in tests/*.php; do php "$test"; done
    echo 'Preflight passed; no changes.'; exit
fi
[[ $EUID == 0 ]] || fail 'Run as root.'
[[ -z $(find "$SOURCE" \( ! -user root -o -perm /022 -o -type l -o \( ! -type f ! -type d \) \) -print -quit) ]] || fail 'Use an independently verified, root-owned release with no writable files or symlinks.'
[[ -z ${CLIMATE_CONFIG:-} ]] || fail 'Unset CLIMATE_CONFIG before administrative operations.'
if [[ $MODE == --upgrade ]]; then
    [[ -t 0 ]] || fail 'Use an interactive root terminal.'
    read -r -p 'Database backed up and application quiesced? Type UPGRADE: ' answer
    [[ $answer == UPGRADE ]] || fail 'Cancelled.'
    bash migrate.sh --upgrade; exit
fi
if [[ $MODE == --repair ]]; then
    bash "$SOURCE/install.sh" --check
    bash migrate.sh --check
    runuser -u www-data -- test -r "$PRIVATE/config.php"
    runuser -u www-data -- test -r "$PRIVATE/tado.key"
    apache2ctl configtest
    systemctl is-active apache2
    systemctl is-active climate-gateway-monitor.timer
    systemctl list-unit-files 'climate-gateway*' --no-pager
    echo 'Diagnostics passed; no changes. Inspect optional services separately.'; exit
fi
[[ -t 0 && -t 1 ]] || fail 'Interactive terminal required.'
# Debian release packages only. Prefer existing compatible PHP CLI/FPM pair.
. /etc/os-release
[[ $ID == debian && $VERSION_ID =~ ^(12|13)$ ]] || fail 'Only Debian 12 and 13 are supported by this installer.'
PHP_VER=$([[ $VERSION_ID == 12 ]] && echo 8.2 || echo 8.4)
if ((DEBUG)); then printf "Detected Debian %s; default PHP %s\n" "$VERSION_ID" "$PHP_VER"; fi
if command -v php >/dev/null; then
    existing=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
    [[ $existing =~ ^8\.[234]$ ]] || fail 'Existing PHP CLI is not a supported 8.2-8.4 version; resolve manually.'
    PHP_VER=$existing
fi
packages=(apache2 ca-certificates curl openssl "php${PHP_VER}-cli" "php${PHP_VER}-fpm" "php${PHP_VER}-mysql" "php${PHP_VER}-curl" "php${PHP_VER}-common" python3)
if ((WITH_HAP)); then packages+=(python3-venv avahi-utils); fi
if ((WITH_PASSKEYS)); then packages+=(composer unzip "php${PHP_VER}-mbstring" "php${PHP_VER}-xml"); fi
if [[ $MODE == --update-dependencies ]]; then
    # Do not implicitly install another database client/server on an existing installation.
    command -v mysql >/dev/null || fail 'Install a client matching your existing database server first.'
    printf 'APT packages: %s\n' "${packages[*]}"
    read -r -p 'Package updates may restart shared services. Type UPDATE to continue: ' answer
    [[ $answer == UPDATE ]] || fail 'Cancelled.'
    apt-get update; apt-get install -y --no-remove --no-install-recommends "${packages[@]}"
    bash "$SOURCE/install.sh" --check; exit
fi
exec 9>/run/lock/climate-gateway-upgrade.lock
flock -n 9 || fail 'Another deployment is running.'
# Refuse any existing installation or partial installation. No auto-delete/retry.
for path in "$BASE" "$PRIVATE" "$STATE" "$SITE" /etc/apache2/sites-enabled/climate-gateway.conf /etc/systemd/system/climate-gateway{,-monitor,-hap,-hap-monitor}.{service,timer}; do
    [[ ! -e $path && ! -L $path ]] || fail "Existing path: $path. Use upgrade or manual recovery, not fresh install."
done
printf 'Climate Gateway %s | Debian %s | PHP %s\n' "$VERSION" "$VERSION_ID" "$PHP_VER"
read -r -p 'Permanent DNS hostname (e.g. climate.example.org): ' HOST
[[ ${#HOST} -le 253 && $HOST =~ ^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?$ && $HOST == *.* && $HOST != *..* && ! $HOST =~ ^[0-9.]+$ ]] || fail 'Enter a DNS hostname, not a URL or IP.'
HOST=${HOST,,}
read -r -p 'Database name [climate_gateway]: ' DB; DB=${DB:-climate_gateway}
read -r -p 'Database user [climate_gateway]: ' DB_USER; DB_USER=${DB_USER:-climate_gateway}
[[ $DB =~ ^[a-zA-Z][a-zA-Z0-9_]{0,47}$ && $DB_USER =~ ^[a-zA-Z][a-zA-Z0-9_]{0,31}$ ]] || fail 'Unsafe database identifier.'
DB_MODE=existing
if ! command -v mysql >/dev/null || ! mysql --no-defaults --protocol=socket -uroot -Nse 'SELECT 1' >/dev/null 2>&1; then
    # If any DB installation is detected, do not install a competing server.
    if command -v mysqld >/dev/null || command -v mariadbd >/dev/null || dpkg-query -W -f='${db:Status-Status}\n' 'mysql-server*' 'percona-server-server*' 'mariadb-server*' 2>/dev/null | grep -qx installed; then
        fail 'Existing database detected but local root socket login failed. Repair access manually; no competing database will be installed.'
    fi
    command -v mysql >/dev/null && fail 'Database client exists but root socket connection failed. Configure your existing database first.'
    echo 'No local database found. Debian default MariaDB is experimental for this release; MySQL/Percona is preferred.'
    read -r -p 'Install Debian MariaDB on this fresh test host? Type MARIADB or cancel: ' answer
    [[ $answer == MARIADB ]] || fail 'Install a compatible local MySQL/Percona server separately.'
    DB_MODE=mariadb; packages+=(default-mysql-server default-mysql-client)
fi
read -r -p 'Existing fullchain PEM path (empty = self-signed development certificate): ' CERT
KEY=''
if [[ -n $CERT ]]; then
    read -r -p 'Existing private key PEM path: ' KEY
    [[ $CERT == /* && $KEY == /* && -f $CERT && -f $KEY ]] || fail 'Certificate/key must be existing absolute paths.'
    openssl x509 -in "$CERT" -noout -checkhost "$HOST" | grep -Fq 'does match certificate' || fail 'Certificate hostname mismatch.'
    openssl x509 -in "$CERT" -checkend 0 -noout || fail 'Certificate expired.'
    [[ $(openssl x509 -in "$CERT" -pubkey -noout) == "$(openssl pkey -in "$KEY" -pubout)" ]] || fail 'Certificate/key mismatch.'
fi
printf 'Install path: %s\nHTTPS: https://%s\nDB: %s (%s)\nPackages: %s\n' "$BASE" "$HOST" "$DB" "$DB_MODE" "${packages[*]}"
echo 'APT can start/restart package-managed services. No global apt upgrade. No existing sites will be overwritten.'
read -r -p 'Proceed on this fresh host? Type INSTALL: ' answer
[[ $answer == INSTALL ]] || fail 'Cancelled.'
trap 'printf "Installation stopped at line %s. Existing changes are preserved; do not rerun or delete data blindly. See public/INSTALL.html.\n" "$LINENO" >&2' ERR
apt-get update
apt-get install -y --no-remove --no-install-recommends "${packages[@]}"
[[ $(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;') == "$PHP_VER" ]] || fail 'PHP CLI/FPM version mismatch.'
bash "$SOURCE/install.sh" --check
mysql_admin(){ mysql --no-defaults --protocol=socket -uroot "$@"; }
engine=$(mysql_admin -Nse 'SELECT VERSION()')
if [[ $engine == *MariaDB* ]]; then echo "Experimental MariaDB: $engine"; else [[ $engine =~ ^8\.(0|4)\. ]] || fail "Unsupported database version: $engine"; fi
[[ $(mysql_admin -Nse "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$DB'") == 0 ]] || fail 'Database already exists.'
[[ $(mysql_admin -Nse "SELECT COUNT(*) FROM mysql.user WHERE User='$DB_USER'") == 0 ]] || fail 'Database user already exists.'
# Secrets travel via stdin or private file only, not argv, environment or shell trace.
DB_PASSWORD=$(openssl rand -hex 32)
printf "CREATE DATABASE \`%s\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\nCREATE USER '%s'@'localhost' IDENTIFIED BY '%s';\nGRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON \`%s\`.* TO '%s'@'localhost';\n" "$DB" "$DB_USER" "$DB_PASSWORD" "$DB" "$DB_USER" | mysql_admin
install -d -o root -g www-data -m 0750 "$PRIVATE" "$STATE" "$BASE"
install -d -o root -g root -m 0700 "$PRIVATE/tls"
printf '%s\n%s\n%s\n' "$DB" "$DB_USER" "$DB_PASSWORD" | php -r '$c=require "config.example.php"; $c["dsn"]="mysql:host=localhost;dbname=".trim(fgets(STDIN)).";charset=utf8mb4";$c["user"]=trim(fgets(STDIN));$c["password"]=trim(fgets(STDIN));$c["passkeys"]["origin"]="https://".$argv[1];$c["physical_control"]["enabled"]=false;echo "<?php\nreturn ".var_export($c,true).";\n";' "$HOST" > "$PRIVATE/config.php"
unset DB_PASSWORD
openssl rand -hex 32 > "$PRIVATE/tado.key"
chown root:www-data "$PRIVATE/config.php" "$PRIVATE/tado.key"; chmod 0640 "$PRIVATE/config.php" "$PRIVATE/tado.key"
if [[ -n $CERT ]]; then install -m 0644 "$CERT" "$PRIVATE/tls/fullchain.pem"; install -m 0600 "$KEY" "$PRIVATE/tls/server.key"; else
    openssl req -x509 -newkey rsa:2048 -nodes -days 90 -sha256 -subj "/CN=$HOST" -addext "subjectAltName=DNS:$HOST" -keyout "$PRIVATE/tls/server.key" -out "$PRIVATE/tls/fullchain.pem"
fi
release="climate-gateway_v$VERSION"
cp -a "$SOURCE" "$BASE/$release"
chown -R root:www-data "$BASE/$release"
find "$BASE/$release" -type d -exec chmod 2750 {} +
find "$BASE/$release" -type f -exec chmod 0640 {} +
chmod 0750 "$BASE/$release/install.sh" "$BASE/$release/migrate.sh"
ln -s "$release" "$BASE/climate-gateway"; ln -s "$release/public" "$BASE/public"
cd "$BASE/climate-gateway"
php bin/tools/initialize-schema.php
bash migrate.sh --check
php bin/setup.php
runuser -u www-data -- php bin/migrate.php --check
# Apache named site only; do not disable default or shared sites.
cat > "$SITE" <<EOF
<VirtualHost *:80>
    ServerName $HOST
    Redirect permanent / https://$HOST/
</VirtualHost>
<VirtualHost *:443>
    ServerName $HOST
    DocumentRoot $BASE/public
    SSLEngine on
    SSLCertificateFile $PRIVATE/tls/fullchain.pem
    SSLCertificateKeyFile $PRIVATE/tls/server.key
    <Directory "$BASE/public">
        Options -Indexes +FollowSymLinks
        AllowOverride None
        Require all granted
        DirectoryIndex index.php
        CGIPassAuth On
        AddType application/manifest+json .webmanifest
        AddType text/javascript .js
        RewriteEngine On
        RewriteCond %{REQUEST_FILENAME} !-f
        RewriteCond %{REQUEST_FILENAME} !-d
        RewriteRule ^ index.php [QSA,L]
        <FilesMatch "\\.php$">
            SetHandler "proxy:unix:/run/php/php$PHP_VER-fpm.sock|fcgi://localhost"
        </FilesMatch>
    </Directory>
    Header always set X-Content-Type-Options nosniff
    Header always set X-Frame-Options DENY
    Header always set Referrer-Policy no-referrer
    Header always set Permissions-Policy "camera=(), microphone=(), geolocation=()"
</VirtualHost>
EOF
a2enmod ssl rewrite headers proxy_fcgi setenvif mime
systemctl enable --now "php$PHP_VER-fpm" apache2
a2ensite climate-gateway.conf
if ! apache2ctl configtest; then a2dissite climate-gateway.conf; fail 'Apache config failed; new site disabled.'; fi
systemctl reload apache2
# Check the actual named vhost, TLS, PHP and DB without bypassing certificate verification.
TLS_ARGS=(); [[ -n $CERT ]] || TLS_ARGS=(--cacert "$PRIVATE/tls/fullchain.pem")
for attempt in {1..5}; do
    if response=$(curl -fsS --max-time 10 "${TLS_ARGS[@]}" --resolve "$HOST:443:127.0.0.1" "https://$HOST/api/v1/auth/options") && printf '%s' "$response" | php -r '$x=json_decode(stream_get_contents(STDIN),true);exit(is_bool($x["data"]["passkeys_available"]??null)?0:1);'; then break; fi
    [[ $attempt != 5 ]] || fail 'Named HTTPS API health check failed. Check Apache vhost ordering, FPM and certificate chain.'; sleep 2
done
install_unit(){ sed -e "s|/var/www/vhosts/tado-gateway/by-chatgpt/httpdocs/public/../bin/|$BASE/climate-gateway/bin/|g" -e "s|/var/www/vhosts/tado-gateway/by-chatgpt/httpdocs/climate-gateway|$BASE/climate-gateway|g" -e "s|/usr/bin/php |/usr/bin/php$PHP_VER |g" "systemd/$1" > "/etc/systemd/system/$1"; chmod 0644 "/etc/systemd/system/$1"; }
install_unit climate-gateway-monitor.service; install_unit climate-gateway-monitor.timer
if ((WITH_HAP)); then
    install -d -o www-data -g www-data -m 0700 "$STATE/hap"
    python3 -m venv "$STATE/hap-venv"
    # Download wheels as an unprivileged temporary user; no root source builds.
    wheels=$(mktemp -d /tmp/climate-hap.XXXXXXXX); chown nobody:nogroup "$wheels"
    install -o nobody -g nogroup -m 0600 services/hap/requirements.txt "$wheels/requirements.txt"
    if ! runuser -u nobody -- env HOME="$wheels" PIP_CONFIG_FILE=/dev/null python3 -m venv "$wheels/download-venv" || ! runuser -u nobody -- env HOME="$wheels" PIP_CONFIG_FILE=/dev/null "$wheels/download-venv/bin/python" -m pip download --only-binary=:all: --dest "$wheels" -r "$wheels/requirements.txt"; then rm -rf -- "$wheels"; fail "HAP wheel download failed; base installation preserved."; fi
    "$STATE/hap-venv/bin/python" -m pip --isolated install --no-index --only-binary=:all: --find-links "$wheels" -r services/hap/requirements.txt
    rm -rf -- "$wheels"
    "$STATE/hap-venv/bin/python" -m pip check
    chgrp -R www-data "$STATE/hap-venv"; chmod -R g+rX,g-w,o-rwx "$STATE/hap-venv"
    runuser -u www-data -- "$STATE/hap-venv/bin/python" -c 'import aiohomekit'
    for unit in climate-gateway-hap.service climate-gateway-hap-monitor.service climate-gateway-hap-monitor.timer; do install_unit "$unit"; done
fi
if ((WITH_PASSKEYS)); then
    # Build as an unprivileged user in an isolated temporary directory, not as the web service account.
    work=$(mktemp -d /tmp/climate-passkeys.XXXXXXXX); chown nobody:nogroup "$work"
    install -o nobody -g nogroup -m 0600 dependencies/passkeys/composer.json "$work/composer.json"
    if runuser -u nobody -- env HOME="$work" COMPOSER_HOME="$work/composer-home" composer --working-dir="$work" install --no-interaction --no-dev --no-plugins --no-scripts --prefer-dist && runuser -u nobody -- env HOME="$work" COMPOSER_HOME="$work/composer-home" composer --working-dir="$work" audit --no-dev && php -r '$x=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);foreach($x["packages"] as $p)if($p["name"]==="lbuchs/webauthn"&&ltrim($p["version"],"v")==="2.2.0"&&($p["source"]["reference"]??null)==="20adb4a240c3997bd8cac7dc4dde38ab0bea0ed1")exit(0);exit(1);' "$work/composer.lock"; then
        [[ -z $(find "$work/vendor" -type l -print -quit) ]] || fail 'Unexpected dependency symlink.'
        install -d -o root -g www-data -m 0750 "$STATE/passkeys"
        cp -a "$work/vendor" "$work/composer.lock" "$STATE/passkeys/"
        chown -R root:www-data "$STATE/passkeys"; find "$STATE/passkeys" -type d -exec chmod 0750 {} +; find "$STATE/passkeys" -type f -exec chmod 0640 {} +
        runuser -u www-data -- php -r 'require "/var/lib/climate-gateway/passkeys/vendor/autoload.php";exit(class_exists("lbuchs\\WebAuthn\\WebAuthn")?0:1);'
        rm -rf -- "$work"
        echo 'Passkey library installed; enable only after reviewing docs/PASSKEYS.md.'
    else rm -rf -- "$work"; fail 'Optional passkey dependency installation/audit failed. Base site is preserved.'; fi
fi
systemctl daemon-reload
systemctl enable --now climate-gateway-monitor.timer
if ((WITH_HAP)); then
    systemctl enable --now climate-gateway-hap.service
    for attempt in {1..15}; do [[ -S /run/climate-gateway-hap/control.sock ]] && systemctl is-active --quiet climate-gateway-hap.service && break; sleep 1; done
    [[ -S /run/climate-gateway-hap/control.sock ]] && systemctl is-active --quiet climate-gateway-hap.service || fail 'HAP socket not ready.'
    systemctl enable --now climate-gateway-hap-monitor.timer
fi
printf 'Installed %s at https://%s\nManual: https://%s/INSTALL.html\nPhysical control and passkeys are disabled until explicitly enabled.\n' "$VERSION" "$HOST" "$HOST"
