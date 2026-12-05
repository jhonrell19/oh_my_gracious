<?php

declare(strict_types=1);

/**
 * Supabase/PostgreSQL staging connector.
 * Not yet integrated with the MySQL application. Keep the current db.php unchanged.
 */
require_once __DIR__ . '/config.php';

function omgSupabasePdo(): PDO
{
    if (!extension_loaded('pdo_pgsql')) {
        throw new RuntimeException('PHP pdo_pgsql extension is not installed.');
    }

    $host = (string)env('SUPABASE_DB_HOST', '');
    $port = (string)env('SUPABASE_DB_PORT', '5432');
    $name = (string)env('SUPABASE_DB_NAME', 'postgres');
    $user = (string)env('SUPABASE_DB_USER', '');
    $password = (string)env('SUPABASE_DB_PASSWORD', '');
    $schema = (string)env('SUPABASE_DB_SCHEMA', 'omg_staging');

    if ($host === '' || $user === '' || $password === '') {
        throw new RuntimeException('Supabase database environment variables are missing.');
    }
    if (!preg_match('/^[0-9]{2,5}$/D', $port) || (int)$port > 65535) {
        throw new RuntimeException('Invalid database port.');
    }
    foreach ([$name, $schema] as $identifier) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier)) {
            throw new RuntimeException('Invalid database identifier.');
        }
    }
    if (preg_match('/[;\s\x00-\x1f]/', $host)) {
        throw new RuntimeException('Invalid database host.');
    }

    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=require', $host, $port, $name);
    $pdo = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        // Send each query with its parameters in ONE network round trip (PQexecParams)
        // instead of prepare + execute + deallocate. Values are still sent separately
        // from the SQL text by the server protocol, never interpolated client-side.
        PDO::PGSQL_ATTR_DISABLE_PREPARES => true,
        PDO::ATTR_TIMEOUT => 20,
    ]);

    // The imported schema is private and is not exposed through Supabase's API.
    // Match the salon booking calendar's Manila-local date/time expectations.
    // Both settings are sent together to save a round trip.
    $pdo->exec('SET search_path TO "' . $schema . '", pg_catalog; SET TIME ZONE \'Asia/Manila\'');
    return $pdo;
}

/** One Supabase connection per PHP request, shared by the app and the payment secret store. */
function omgSupabaseSharedPdo(): PDO
{
    static $pdo = null;
    return $pdo ??= omgSupabasePdo();
}
