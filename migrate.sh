#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")"
case ${1:---check} in
--help) echo 'Usage: migrate.sh --check | --status | --dry-run | --upgrade';;
--check|--status|--dry-run|--upgrade) php bin/migrate.php "${1:---check}";;
*) exit 2;; esac
