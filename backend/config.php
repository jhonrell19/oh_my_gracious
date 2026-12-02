<?php

declare(strict_types=1);

function loadEnvFile(string $path): void
{
    if (!is_file($path)) return;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if ($key === '') continue;
        if ((str_starts_with($value, '"') && str_ends_with($value, '"')) || (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
            $value = substr($value, 1, -1);
        }
        if (getenv($key) !== false) continue;
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }
}

loadEnvFile(dirname(__DIR__) . '/.env');

function env(string $key, ?string $default = null): ?string
{
    $value = $_ENV[$key] ?? getenv($key);
    return ($value === false || $value === null || $value === '') ? $default : (string)$value;
}

define('APP_ENV', env('APP_ENV', 'local'));
// On Render, prefer its externally advertised HTTPS URL over APP_URL so redirects
// never expose the container's internal HTTP port (10000).
$appUrl = APP_ENV === 'production'
    ? env('RENDER_EXTERNAL_URL', env('APP_URL', 'http://localhost/oh_my_gracious'))
    : env('APP_URL', 'http://localhost/oh_my_gracious');
define('APP_URL', rtrim((string)$appUrl, '/'));
define('APP_TIMEZONE', env('APP_TIMEZONE', 'Asia/Manila'));
date_default_timezone_set((string)APP_TIMEZONE);

// Google is the only external/social authentication provider supported by this build.
define('GOOGLE_CLIENT_ID', env('GOOGLE_CLIENT_ID', ''));


require_once __DIR__.'/secret-store.php';

$paymentConfig = null;
$paymentConfigFailed = false;
try {
    $paymentConfig = savedPaymentConfig();
} catch (Throwable $e) {
    error_log('Payment configuration unavailable.');
    $paymentConfigFailed = true;
    $paymentConfig = null;
}
define('PAYMONGO_SECRET_KEY', $paymentConfig['key'] ?? env('PAYMONGO_SECRET_KEY', ''));
define('PAYMONGO_WEBHOOK_SECRET', $paymentConfig['webhook'] ?? env('PAYMONGO_WEBHOOK_SECRET', ''));
define('PAYMONGO_PAYMENT_METHODS', $paymentConfig['methods'] ?? env('PAYMONGO_PAYMENT_METHODS', 'card,gcash,paymaya,qrph'));
define('PAYMONGO_ACTIVE', !$paymentConfigFailed && ($paymentConfig['enabled'] ?? (env('PAYMONGO_ENABLED', 'false') === 'true')));
function paymongoEnabled(): bool
{
    return env('PAYMONGO_PAUSED', 'false') !== 'true' && PAYMONGO_ACTIVE
        && preg_match('/^sk_(test|live)_/', PAYMONGO_SECRET_KEY) === 1
        && PAYMONGO_WEBHOOK_SECRET !== '';
}
if (APP_ENV === 'production') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    if (parse_url(APP_URL, PHP_URL_SCHEME) !== 'https') {
        http_response_code(503);
        exit('Production requires an HTTPS APP_URL.');
    }
}
