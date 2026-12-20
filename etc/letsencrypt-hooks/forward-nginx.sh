#!/bin/bash
# =====================================================================
# Mcaster1StackSmith — Let's Encrypt deploy hook for HTTP forwarding rules
#
# Install path on the server:
#   /etc/letsencrypt/renewal-hooks/deploy/forward-nginx.sh
#
# Behaviour:
#   - Runs after every successful certbot renewal.
#   - $RENEWED_LINEAGE is the certificate's live directory, e.g.
#     /etc/letsencrypt/live/redirect-test.mcaster1.net.
#   - The script scans /etc/nginx/sites-enabled/forward-*.conf for any
#     reference to that lineage. If at least one matches, it reloads nginx
#     (never restart — per project hard rules: no service restart).
#
# Notes:
#   - Never logs or echoes private key bytes.
#   - Reload uses `nginx -s reload`. If the config is broken, nginx -t is
#     run first to fail fast and surface the error to certbot's log.
# =====================================================================

set -euo pipefail

# certbot exposes RENEWED_LINEAGE during deploy hooks.
LINEAGE="${RENEWED_LINEAGE:-}"
if [[ -z "$LINEAGE" ]]; then
    # Triggered manually with no lineage — nothing safe to do.
    echo "forward-nginx: RENEWED_LINEAGE unset, exiting"
    exit 0
fi

CERT_NAME="$(basename "$LINEAGE")"
SITES_DIR="/etc/nginx/sites-enabled"

# Look for any forwarding vhost that uses this lineage. Forwarding vhosts
# always live at /etc/nginx/sites-enabled/forward-<zone>.conf. We never
# touch any other vhost from this hook.
if ! ls "$SITES_DIR"/forward-*.conf >/dev/null 2>&1; then
    echo "forward-nginx: no forwarding vhosts present, skipping reload"
    exit 0
fi

if ! grep -rqsF "$LINEAGE" "$SITES_DIR"/forward-*.conf; then
    echo "forward-nginx: lineage $CERT_NAME not used by any forwarding vhost"
    exit 0
fi

# Validate config before reloading. If validation fails, exit non-zero so
# certbot surfaces the failure.
if ! nginx -t 2>/dev/null; then
    echo "forward-nginx: nginx -t failed; refusing reload" >&2
    nginx -t
    exit 1
fi

# Reload, never restart.
nginx -s reload
echo "forward-nginx: reloaded nginx for $CERT_NAME"
