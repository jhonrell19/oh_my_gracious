#!/bin/sh
# Render Free has no interactive shell: perform read-only Supabase connectivity
# verification when configured, then always launch Apache unchanged.
# Never print database credentials, SQL data, or personally identifiable information.
if [ -n "${SUPABASE_DB_HOST:-}" ] && [ -n "${SUPABASE_DB_USER:-}" ] && [ -n "${SUPABASE_DB_PASSWORD:-}" ]; then
    if php /var/www/html/backend/pg-preflight.php > /tmp/omg-supabase-preflight.log 2>&1; then
        echo '[OMG SUPABASE PREFLIGHT] PASS: Staging PostgreSQL is reachable and snapshot counts match.'
    else
        echo '[OMG SUPABASE PREFLIGHT] FAIL: PostgreSQL connection or snapshot check failed. Do not enable DB_DRIVER=pgsql.'
        grep '^PREFLIGHT_DIAGNOSIS=' /tmp/omg-supabase-preflight.log | head -n 1 || true
    fi
else
    echo '[OMG SUPABASE PREFLIGHT] SKIP: Supabase configuration not supplied.'
fi
exec apache2-foreground
