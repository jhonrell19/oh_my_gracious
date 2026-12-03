#!/bin/sh
# Render Free has no interactive shell: perform read-only Supabase connectivity
# verification when configured, then always launch Apache unchanged.
# Never print database credentials, SQL data, or personally identifiable information.
# Ensure the explicitly configured temporary payment storage exists at runtime.
# Render Free's filesystem is ephemeral: do not rely on files here across redeploys.
# Never create arbitrary paths from user-controlled environment values.
if [ "${PRIVATE_STORAGE_DIR:-}" = "/tmp/omg-private" ]; then
    mkdir -p /tmp/omg-private
    chown www-data:www-data /tmp/omg-private
    chmod 700 /tmp/omg-private
    echo '[OMG PAYMENT STORAGE] Temporary private directory ready (not persistent).'
fi

# One-time MySQL -> Supabase data copy. Inert unless explicitly requested; the script
# itself refuses to run once DB_DRIVER=pgsql, and rolls back on any error.
if [ "${OMG_COPY_MYSQL_TO_SUPABASE:-}" = "run" ]; then
    php /var/www/html/tools/copy-mysql-to-supabase.php || true
fi

if [ -n "${SUPABASE_DB_HOST:-}" ] && [ -n "${SUPABASE_DB_USER:-}" ] && [ -n "${SUPABASE_DB_PASSWORD:-}" ]; then
    if php /var/www/html/backend/pg-preflight.php > /tmp/omg-supabase-preflight.log 2>&1; then
        echo '[OMG SUPABASE PREFLIGHT] PASS: PostgreSQL application tables and constraints are accessible.'
    else
        echo '[OMG SUPABASE PREFLIGHT] FAIL: PostgreSQL readiness check failed. Review the diagnosis before serving database-backed requests.'
        grep '^PREFLIGHT_DIAGNOSIS=' /tmp/omg-supabase-preflight.log | head -n 1 || true
    fi
else
    echo '[OMG SUPABASE PREFLIGHT] SKIP: Supabase configuration not supplied.'
fi
php /var/www/html/backend/qrph-preflight.php
exec apache2-foreground
