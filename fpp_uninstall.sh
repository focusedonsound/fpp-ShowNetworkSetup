#!/bin/bash
#
# fpp-ShowNetworkSetup uninstaller.
#
# Removing this plugin does NOT revert any Show Network you configured with it:
# the interface, DHCP, proxy, and forwarding settings live in FPP core's own
# configuration and keep working. This only removes the wizard's saved choices.
#
set -euo pipefail

PLUGIN_ID="fpp-ShowNetworkSetup"
MEDIADIR="${MEDIADIR:-/home/fpp/media}"
STATE_DIR="${MEDIADIR}/plugindata/${PLUGIN_ID}"

log() { echo "[${PLUGIN_ID}] $*"; }

log "Uninstalling ${PLUGIN_ID}"
log "Note: your Show Network configuration stays in effect; only the wizard's saved settings are removed."

rm -rf "${STATE_DIR}" 2>/dev/null || true

log "Done."
