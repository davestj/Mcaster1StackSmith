#!/usr/bin/env bash
# vault-seed.sh — Seed StackSmith secrets into HashiCorp Vault KV v2
#
# Run once after Vault is initialized and unsealed.
# Requires: VAULT_ADDR and VAULT_TOKEN environment variables (or pass as args).
#
# Usage:
#   export VAULT_ADDR=https://10.3.3.4:30820
#   export VAULT_TOKEN=hvs.xxxxxxxxxxxxx
#   ./scripts/vault-seed.sh
#
# The secrets are written to Vault's KV v2 engine under "secret/stacksmith/*".
# After seeding, create /opt/stacksmith/vault-token on the StackSmith server
# containing the app-specific Vault token (NOT the root token in production).

set -euo pipefail

VAULT_ADDR="${VAULT_ADDR:-https://10.3.3.4:30820}"
VAULT_TOKEN="${VAULT_TOKEN:-}"

if [ -z "$VAULT_TOKEN" ]; then
    echo "ERROR: VAULT_TOKEN not set. Export it or pass as env var."
    echo "  export VAULT_TOKEN=hvs.xxxxxxxxx"
    exit 1
fi

CURL="curl -sk -H X-Vault-Token:${VAULT_TOKEN}"

echo "=== StackSmith Vault Seed ==="
echo "Vault: $VAULT_ADDR"
echo ""

# Enable KV v2 if not already
echo "[1/6] Enabling KV v2 secrets engine..."
$CURL -X POST "${VAULT_ADDR}/v1/sys/mounts/secret" \
  -d '{"type":"kv","options":{"version":"2"}}' 2>/dev/null || echo "  (already enabled)"

# AD / Samba credentials
echo "[2/6] Writing stacksmith/ad..."
$CURL -X POST "${VAULT_ADDR}/v1/secret/data/stacksmith/ad" \
  -d '{
    "data": {
      "username": "Administrator",
      "password": "CHANGE_ME_AD_PASSWORD",
      "domain": "bthlcorp.local",
      "dc_host": "127.0.0.1"
    }
  }'
echo ""

# SSH sudo password for KVM hosts
echo "[3/6] Writing stacksmith/ssh..."
$CURL -X POST "${VAULT_ADDR}/v1/secret/data/stacksmith/ssh" \
  -d '{
    "data": {
      "sudo_password": "CHANGE_ME_SUDO_PASSWORD",
      "ssh_user": "dstjohn"
    }
  }'
echo ""

# DNS TSIG key for nsupdate
echo "[4/6] Writing stacksmith/dns..."
$CURL -X POST "${VAULT_ADDR}/v1/secret/data/stacksmith/dns" \
  -d '{
    "data": {
      "tsig_key": "hmac-sha256:rndc-key:CHANGE_ME_TSIG_KEY"
    }
  }'
echo ""

# SMTP credentials
echo "[5/6] Writing stacksmith/smtp..."
$CURL -X POST "${VAULT_ADDR}/v1/secret/data/stacksmith/smtp" \
  -d '{
    "data": {
      "host": "smtppro.zoho.com",
      "port": "587",
      "user": "dstjohn@mcaster1.com",
      "password": "CHANGE_ME_SMTP_PASSWORD",
      "from": "info@mcaster1.com",
      "from_name": "Mcaster1 StackSmith"
    }
  }'
echo ""

# Database credentials
echo "[6/6] Writing stacksmith/database..."
$CURL -X POST "${VAULT_ADDR}/v1/secret/data/stacksmith/database" \
  -d '{
    "data": {
      "host": "127.0.0.1",
      "port": "3306",
      "name": "mcaster1_stacksmith",
      "user": "mc1local",
      "password": "CHANGE_ME_DB_PASSWORD"
    }
  }'
echo ""

echo ""
echo "=== Seed complete ==="
echo ""
echo "IMPORTANT: Replace all CHANGE_ME_* values with real credentials:"
echo "  vault kv put secret/stacksmith/ad password='real-password'"
echo "  vault kv put secret/stacksmith/ssh sudo_password='real-password'"
echo "  vault kv put secret/stacksmith/dns tsig_key='real-key'"
echo ""
echo "Then create the app token file on the StackSmith server:"
echo "  echo 'hvs.app-token-here' > /opt/stacksmith/vault-token"
echo "  chmod 600 /opt/stacksmith/vault-token"
echo "  chown www-data:www-data /opt/stacksmith/vault-token"
