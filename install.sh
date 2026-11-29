#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")"
case ${1:---check} in
--help) echo 'Usage: install.sh --check | --install | --upgrade | --help'; exit;;
--check|--install|--upgrade) ;;
*) exit 2;; esac
for cmd in php apache2 mysql; do command -v "$cmd" >/dev/null || { echo "Missing $cmd"; exit 1; }; done
php -r 'exit(PHP_VERSION_ID>=80200 && extension_loaded("pdo_mysql") && extension_loaded("curl") && extension_loaded("sodium") && defined("PASSWORD_ARGON2ID") ? 0 : 1);'
find src public bin -name '*.php' -exec php -l {} \;
for test in tests/*.php; do php "$test"; done
case ${1:---check} in
--check) echo 'Preflight passed; no changes.';;
--install) echo 'Fresh installation requires administrator database and Apache setup; see docs/INSTALL.md.'; exit 2;;
--upgrade) ./migrate.sh --upgrade; echo 'Schema preflight passed. Follow docs/UPGRADE-0.5.14.md for backup and controlled activation.';;
esac
