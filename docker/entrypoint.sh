#!/bin/bash
# ============================================================================
# Mcaster1StackSmith — Celenite Stack Entrypoint
# C++ compiled core + PHP 8.4 FPM UI + Docker socket access
# ============================================================================
set -e

echo "[celenite] Mcaster1StackSmith starting..."
echo "[celenite] Architecture: Celenite Stack (C++ core + PHP 8.4 FPM + Qt6 Desktop)"
echo "[celenite] Runtime: Debian Trixie + PHP 8.4"

DB_HOST="${DB_HOST:-mariadb}"
DB_PORT="${DB_PORT:-3306}"
DB_USER="${DB_USER:-DUMMY_MARIADB_USER_SET_VIA_VAULT}"
DB_PASS="${DB_PASS:-changeme123}"
DB_NAME="${DB_NAME:-mcaster1_stacksmith}"

echo "[celenite] Waiting for MariaDB at ${DB_HOST}:${DB_PORT}..."
for i in $(seq 1 30); do
    if mariadb -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USER" -p"$DB_PASS" -e "SELECT 1" >/dev/null 2>&1; then
        echo "[celenite] MariaDB is ready."
        break
    fi
    [ "$i" -eq 30 ] && echo "[celenite] ERROR: MariaDB not ready." && exit 1
    sleep 1
done

# Auto-init database
TABLE_COUNT=$(mariadb -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USER" -p"$DB_PASS" -N -e \
    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='${DB_NAME}';" 2>/dev/null || echo "0")

if [ "$TABLE_COUNT" = "0" ] && [ -f /app/sql/schema.sql ]; then
    echo "[celenite] Loading schema into ${DB_NAME}..."
    mariadb -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" < /app/sql/schema.sql
    echo "[celenite] Schema loaded ($(mariadb -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USER" -p"$DB_PASS" -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='${DB_NAME}';" 2>/dev/null) tables)."
fi

# Check Docker socket and fix permissions
if [ -S /var/run/docker.sock ]; then
    SOCK_GID=$(stat -c '%g' /var/run/docker.sock)
    if ! id -G mcaster1 | grep -qw "$SOCK_GID"; then
        groupmod -g "$SOCK_GID" docker 2>/dev/null || groupadd -g "$SOCK_GID" dockerhost 2>/dev/null
        usermod -aG "$SOCK_GID" mcaster1 2>/dev/null
    fi
    chmod 660 /var/run/docker.sock 2>/dev/null
    echo "[celenite] Docker socket available (gid=$SOCK_GID) — container management enabled."
else
    echo "[celenite] WARNING: Docker socket not mounted. Container management disabled."
fi

mkdir -p /app/logs /run/php
chown mcaster1:mcaster1 /app/logs /run/php

echo "[celenite] Starting PHP 8.4 FPM (Celenite UI layer)..."
php-fpm8.4 --daemonize

echo "[celenite] Starting C++ daemon (Celenite compiled core)..."
echo "[celenite] Web UI: https://0.0.0.0:9580"
echo "[celenite] API:    https://0.0.0.0:9581"
exec su -s /bin/bash mcaster1 -c "/app/build/mcaster1-stacksmith -c /app/etc/Mcaster1StackSmith.yaml"
