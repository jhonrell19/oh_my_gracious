<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';

// MySQL remains the default. Supabase is opt-in after end-to-end validation.
$driver = strtolower(trim((string)env('DB_DRIVER', 'mysql')));
if (!in_array($driver, ['mysql', 'pgsql'], true)) {
    http_response_code(503);
    exit('Unsupported database driver.');
}
if ($driver === 'mysql') mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    if ($driver === 'pgsql') {
        require_once __DIR__ . '/pg-connection.php';
        require_once __DIR__ . '/pg-mysqli-compat.php';
        $conn = new PgMysqliConnection(omgSupabaseSharedPdo());
    } else {

        $host = (string)env('DB_HOST', '127.0.0.1');
        $user = (string)env('DB_USER', 'root');
        $password = (string)env('DB_PASSWORD', '');
        $database = (string)env('DB_NAME', 'oh_my_gracious');
        $port = (int)env('DB_PORT', '3306');

        if (filter_var(env('DB_SSL', 'false'), FILTER_VALIDATE_BOOLEAN)) {
            $conn = mysqli_init();
            if ($conn === false) {
                throw new RuntimeException('Could not initialize MySQL connection.');
            }
            $conn->ssl_set(null, null, null, null, null);
            $conn->real_connect($host, $user, $password, $database, $port, null, MYSQLI_CLIENT_SSL);
        } else {
            $conn = new mysqli($host, $user, $password, $database, $port);
        }

        $conn->set_charset('utf8mb4');
        $conn->query("SET time_zone = '" . date('P') . "'");
    }
} catch (Throwable $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Database connection failed.']);
    } else {
        echo 'The application could not connect to the database.';
    }
    exit;
}
