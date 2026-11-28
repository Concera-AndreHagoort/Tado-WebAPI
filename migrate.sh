#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")"
case ${1:---check} in
--help) echo 'Usage: migrate.sh --check | --status | --dry-run | --upgrade';;
--check|--status|--dry-run|--upgrade) php bin/migrate.php;;
*) exit 2;; esac
