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

/** True when running on Render (Render sets RENDER=true in every service). */
function runningOnRender(): bool
{
    return getenv('RENDER') !== false && getenv('RENDER') !== '';
}

/**
 * The visitor's IP address for rate limiting and audit logs.
 *
 * On Render every request reaches Apache from the local proxy (REMOTE_ADDR is ::1 or a
 * private address), so REMOTE_ADDR alone would put all visitors in one bucket. Render's
 * proxy APPENDS the real connecting address to X-Forwarded-For but keeps whatever the
 * client sent, so only the LAST entry is trustworthy; earlier entries can be forged.
 */
function clientIpFrom(array $server): string
{
    $remote = trim((string)($server['REMOTE_ADDR'] ?? ''));
    $fromProxy = $remote !== '' && filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    $forwarded = (string)($server['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($fromProxy && $forwarded !== '') {
        $parts = array_values(array_filter(array_map('trim', explode(',', $forwarded)), fn($p) => $p !== ''));
        $last = $parts ? end($parts) : '';
        if ($last !== '' && filter_var($last, FILTER_VALIDATE_IP) !== false) return substr($last, 0, 64);
    }
    return substr($remote, 0, 64);
}

function clientIp(): string
{
    return clientIpFrom($_SERVER);
}
// Production: use APP_URL when it is an HTTPS address (e.g. the custom domain https://ohmygracious.online);
// otherwise fall back to Render's own HTTPS URL so redirects never expose the internal port (10000).
$configuredUrl = (string)env('APP_URL', '');
$appUrl = APP_ENV === 'production'
    ? (str_starts_with($configuredUrl, 'https://') ? $configuredUrl : env('RENDER_EXTERNAL_URL', $configuredUrl ?: 'http://localhost/oh_my_gracious'))
    : ($configuredUrl ?: 'http://localhost/oh_my_gracious');
define('APP_URL', rtrim((string)$appUrl, '/'));

// One address for visitors: page visits on another host (e.g. the old onrender.com address) move to APP_URL,
// so sign-in cookies are never split between two domains. Webhooks and non-GET requests are left alone.
if (APP_ENV === 'production' && PHP_SAPI !== 'cli' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $canonHost = strtolower((string)parse_url(APP_URL, PHP_URL_HOST));
    $reqHost = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $reqPath = (string)($_SERVER['REQUEST_URI'] ?? '/');
    if ($canonHost !== '' && $reqHost !== '' && $reqHost !== $canonHost && str_ends_with($reqHost, '.onrender.com')
        && !str_starts_with($reqPath, '/webhooks/') && !str_starts_with($reqPath, '/health')) {
        header('Location: ' . APP_URL . $reqPath, true, 301);
        exit;
    }
}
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
