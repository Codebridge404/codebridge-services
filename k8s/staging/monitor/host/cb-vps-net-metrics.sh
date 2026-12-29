#!/usr/bin/env bash
# Collect host NIC RX/TX byte counters and write Prometheus textfile metrics atomically.
set -euo pipefail

IFACE="${VPS_NET_IFACE:-eth0}"
TEXTFILE_DIR="${VPS_TEXTFILE_DIR:-/var/lib/node_exporter/textfile}"
OUT_FILE="${TEXTFILE_DIR}/cb_host_net.prom"
TMP_FILE="${TEXTFILE_DIR}/.cb_host_net.prom.tmp.$$"

RX_PATH="/sys/class/net/${IFACE}/statistics/rx_bytes"
TX_PATH="/sys/class/net/${IFACE}/statistics/tx_bytes"

if [ ! -r "$RX_PATH" ] || [ ! -r "$TX_PATH" ]; then
    echo "ERROR: Network counters not readable for interface '${IFACE}'." >&2
    exit 1
fi

RX_BYTES="$(tr -dc '0-9' < "$RX_PATH")"
TX_BYTES="$(tr -dc '0-9' < "$TX_PATH")"
NOW_TS="$(date +%s)"

if [ -z "$RX_BYTES" ] || [ -z "$TX_BYTES" ]; then
    echo "ERROR: Empty counter reading for interface '${IFACE}'." >&2
    exit 1
fi

install -d -m 0755 "$TEXTFILE_DIR"

umask 022
cat > "$TMP_FILE" <<EOF
# HELP cb_host_network_receive_bytes_total Host network interface received bytes counter.
# TYPE cb_host_network_receive_bytes_total counter
cb_host_network_receive_bytes_total{device="${IFACE}"} ${RX_BYTES}
# HELP cb_host_network_transmit_bytes_total Host network interface transmitted bytes counter.
# TYPE cb_host_network_transmit_bytes_total counter
cb_host_network_transmit_bytes_total{device="${IFACE}"} ${TX_BYTES}
# HELP cb_host_network_sample_timestamp_seconds Unix timestamp of the last host network counter collection.
# TYPE cb_host_network_sample_timestamp_seconds gauge
cb_host_network_sample_timestamp_seconds{device="${IFACE}"} ${NOW_TS}
EOF

chmod 0644 "$TMP_FILE"
mv -f "$TMP_FILE" "$OUT_FILE"
