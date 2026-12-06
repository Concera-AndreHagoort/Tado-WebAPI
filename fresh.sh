#!/bin/bash
set -euo pipefail
umask 077
script_directory="$(cd -- "$(dirname -- "$0")" && pwd)"
exec python3 "$script_directory/deployment/fresh.py" "$@"
