#!/usr/bin/env bash
# Optional component; invoked by upgrade revision 19 after verified activation.
set -euo pipefail
[[ $EUID == 0 ]] || { echo 'Run as root'; exit 1; }
cd "$(dirname "$0")/../.."
state=/var/lib/climate-gateway/hap
# Keep executable dependencies separate from mutable, private pairing state.
install -d -o root -g www-data -m 0750 /var/lib/climate-gateway
install -d -o www-data -g www-data -m 0700 "$state"
# Do not run package installation with inherited Python or pip overrides.
apt-get install -y python3 python3-venv avahi-utils
python3 -m venv /var/lib/climate-gateway/hap-venv
/var/lib/climate-gateway/hap-venv/bin/python -m pip install -r services/hap/requirements.txt
/var/lib/climate-gateway/hap-venv/bin/python -m pip check
chgrp -R www-data /var/lib/climate-gateway/hap-venv
chmod -R g+rX,g-w,o-rwx /var/lib/climate-gateway/hap-venv
runuser -u www-data -- /var/lib/climate-gateway/hap-venv/bin/python --version
runuser -u www-data -- /var/lib/climate-gateway/hap-venv/bin/python -c 'import aiohomekit; print("aiohomekit import OK")'
install -m 0644 systemd/climate-gateway-hap.service /etc/systemd/system/climate-gateway-hap.service
systemctl daemon-reload
systemctl enable climate-gateway-hap.service
systemctl restart climate-gateway-hap.service
for i in $(seq 1 15); do
    if [[ -S /run/climate-gateway-hap/control.sock ]] && systemctl is-active --quiet climate-gateway-hap.service; then
        sleep 2
        systemctl is-active --quiet climate-gateway-hap.service && [[ -S /run/climate-gateway-hap/control.sock ]] || continue
        echo 'HAP service socket available. Live pairing still requires verification.'
        exit 0
    fi
    sleep 1
done
echo 'HAP service did not become ready; inspect journalctl -u climate-gateway-hap.service' >&2
exit 1
