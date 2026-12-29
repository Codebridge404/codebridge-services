#!/usr/bin/env bash
# Install and enable the host-side systemd timer for CodeBridge K3s textfile network metrics.
# Usage: sudo bash k8s/staging/monitor/host/install.sh
set -euo pipefail

if [ "$(id -u)" -ne 0 ]; then
    echo "ERROR: Please run this installer as root (e.g. sudo bash $0)." >&2
    exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TEXTFILE_DIR="/var/lib/node_exporter/textfile"

install -d -m 0755 "$TEXTFILE_DIR"
install -m 0755 "${SCRIPT_DIR}/cb-vps-net-metrics.sh" /usr/local/bin/cb-vps-net-metrics.sh
install -m 0644 "${SCRIPT_DIR}/cb-vps-net-metrics.service" /etc/systemd/system/cb-vps-net-metrics.service
install -m 0644 "${SCRIPT_DIR}/cb-vps-net-metrics.timer" /etc/systemd/system/cb-vps-net-metrics.timer

systemctl daemon-reload
systemctl enable --now cb-vps-net-metrics.timer
systemctl start cb-vps-net-metrics.service

echo "Installed and started cb-vps-net-metrics.timer."
ls -la "${TEXTFILE_DIR}/cb_host_net.prom"
cat "${TEXTFILE_DIR}/cb_host_net.prom"
