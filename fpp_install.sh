#!/bin/bash
#
# fpp-ShowNetworkSetup installer.
#
# This plugin has no OS packages, daemons, or services. The wizard is PHP + JS
# that drives FPP's own network and proxy APIs. Install just prepares the
# plugindata state directory the wizard saves its chosen settings to.
#
set -euo pipefail

PLUGIN_ID="fpp-ShowNetworkSetup"

# FPP's Plugin Manager may pass these in the environment.
FPPDIR="${FPPDIR:-/opt/fpp}"
MEDIADIR="${MEDIADIR:-/home/fpp/media}"

STATE_DIR="${MEDIADIR}/plugindata/${PLUGIN_ID}/state"

log() { echo "[${PLUGIN_ID}] $*"; }

log "Installing ${PLUGIN_ID}"

mkdir -p "${STATE_DIR}"

# Match ownership to whatever owns the media directory (fpp on a real image).
if command -v stat >/dev/null 2>&1; then
    OWNER="$(stat -c '%U:%G' "${MEDIADIR}" 2>/dev/null || true)"
    if [ -n "${OWNER}" ]; then
        chown -R "${OWNER}" "${MEDIADIR}/plugindata/${PLUGIN_ID}" 2>/dev/null || true
    fi
fi

log "Done. Open FPP -> Plugins -> Show Network Setup to begin."
