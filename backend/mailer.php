<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

/**
 * Render Free blocks normal SMTP ports. If BREVO_API_KEY is configured,
 * send verification links via Brevo's HTTPS transactional-email endpoint.
 * Keep the SMTP path intact for local XAMPP installations.
 */
function sendAppMailBrevo(string $to, string $subject, string $body, ?string $html = null): bool
{
    try {
        $sender = (string)env('MAIL_FROM', '');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Invalid mail address.');
        }
        $data = json_encode([
            'sender' => [
                'name' => (string)env('MAIL_FROM_NAME', 'Oh My Gracious'),
                'email' => $sender,
            ],
            'to' => [['email' => $to]],
            'subject' => $subject,
            'textContent' => $body,
        ] + ($html !== null ? ['htmlContent' => $html] : []) + [
        ], JSON_THROW_ON_ERROR);
        $curl = curl_init('https://api.brevo.com/v3/smtp/email');
        if (!$curl) throw new RuntimeException('Could not initialize HTTP email transport.');
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $data,
                CURLOPT_HTTPHEADER => [
                    'accept: application/json',
                    'content-type: application/json',
                    'api-key: ' . (string)env('BREVO_API_KEY', ''),
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            $response = curl_exec($curl);
            $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($response === false || $code < 200 || $code >= 300) {
                // Never log verification links, provider response bodies, addresses, or API keys.
                error_log('Brevo transactional-email API rejected delivery, HTTP status ' . $code);
                return false;
            }
            return true;
        } finally {
            curl_close($curl);
        }
    } catch (Throwable $e) {
        error_log('Brevo transactional-email API unavailable.');
        return false;
    }
}

/** Send transactional email using the Resend HTTPS API (no SMTP ports required). */
function sendAppMailResend(string $to, string $subject, string $body, ?string $html = null): bool
{
    try {
        $key = (string)env('RESEND_API_KEY', '');
        $sender = (string)env('MAIL_FROM', '');
        $senderName = (string)env('MAIL_FROM_NAME', 'Oh My Gracious Salon');
        if ($key === '' || !filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            error_log('Resend mail configuration invalid.');
            return false;
        }
        $payload = json_encode([
            'from' => $senderName . ' <' . $sender . '>',
            'to' => [$to],
            'subject' => $subject,
            'text' => $body,
        ] + ($html !== null ? ['html' => $html] : []) + [
        ], JSON_THROW_ON_ERROR);
        $curl = curl_init('https://api.resend.com/emails');
        if ($curl === false) throw new RuntimeException('cURL initialization failed.');
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $key,
                    'Content-Type: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            $response = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($response === false || $status < 200 || $status >= 300) {
                // Never log verification links, API credentials, recipient, or response body.
                error_log('Resend transactional-email request failed, HTTP ' . $status);
                return false;
            }
            return true;
        } finally {
            curl_close($curl);
        }
    } catch (Throwable $e) {
        error_log('Resend transactional-email API unavailable.');
        return false;
    }
}

/**
 * Optional zero-domain sender for low-volume demos using Google Apps Script.
 * Shared secret must exist only in Render and Apps Script project properties.
 */
function sendAppMailGoogleScript(string $to, string $subject, string $body, ?string $html = null): bool
{
    try {
        $url = (string)env('GOOGLE_SCRIPT_MAIL_URL', '');
        $secret = (string)env('GOOGLE_SCRIPT_MAIL_SECRET', '');
        $parts = parse_url($url);
        if ($secret === '' || strlen($secret) < 32 || !filter_var($to, FILTER_VALIDATE_EMAIL)
            || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') !== 'script.google.com'
            || !str_starts_with((string)($parts['path'] ?? ''), '/macros/s/')) {
            error_log('Google Script mail configuration invalid.');
            return false;
        }
        $data = json_encode([
            'secret' => $secret,
            'to' => $to,
            'subject' => $subject,
            'body' => $body,
            'html' => $html, // HTML version; the Apps Script sends it as htmlBody (see docs/google-apps-script-mail.gs)
        ], JSON_THROW_ON_ERROR);
        $curl = curl_init($url);
        if ($curl === false) throw new RuntimeException('cURL initialization failed.');
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $data,
                CURLOPT_HTTPHEADER => ['Content-Type: text/plain; charset=utf-8'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 25,
                // Google ContentService responses redirect to googleusercontent.com.
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            ]);
            $response = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $effective = (string)curl_getinfo($curl, CURLINFO_EFFECTIVE_URL);
            $host = strtolower((string)(parse_url($effective, PHP_URL_HOST) ?: ''));
            if ($response === false || $status < 200 || $status >= 300
                || !in_array($host, ['script.google.com', 'script.googleusercontent.com'], true)) {
                error_log('Google Script mail request failed, HTTP ' . $status);
                return false;
            }
            $result = json_decode((string)$response, true);
            return is_array($result) && ($result['ok'] ?? false) === true;
        } finally {
            curl_close($curl);
        }
    } catch (Throwable $e) {
        // Do not log token, destination, email content or API response.
        error_log('Google Script mail transport failed.');
        return false;
    }
}

function sendAppMail(string $to, string $subject, string $body, ?string $html = null): bool
{
    // Local development only: save emails to a folder instead of sending them.
    $outbox = (string)env('MAIL_LOCAL_OUTBOX', '');
    if ($outbox !== '' && env('APP_ENV', 'production') === 'local' && is_dir($outbox)) {
        $n = $outbox . '/' . str_replace('.', '', uniqid('', true));
        file_put_contents($n . '.json', json_encode(['to' => $to, 'subject' => $subject, 'body' => $body]));
        if ($html !== null) file_put_contents($n . '.html', $html);
        return true;
    }
    if ((string)env('GOOGLE_SCRIPT_MAIL_URL', '') !== '') return sendAppMailGoogleScript($to, $subject, $body, $html);
    if ((string)env('RESEND_API_KEY', '') !== '') return sendAppMailResend($to, $subject, $body, $html);
    if ((string)env('BREVO_API_KEY', '') !== '') return sendAppMailBrevo($to, $subject, $body, $html);
    try {
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = (string)env('SMTP_HOST', '');
        $mail->SMTPAuth = true;
        $mail->Username = (string)env('SMTP_USERNAME', '');
        $mail->Password = (string)env('SMTP_PASSWORD', '');
        $security = env('SMTP_ENCRYPTION', 'tls');
        if (!in_array($security, ['tls', 'ssl'], true) || $mail->Host === '') {
            throw new RuntimeException('SMTP configuration is incomplete.');
        }
        $mail->SMTPSecure = $security;
        $mail->Port = (int)env('SMTP_PORT', '587');
        $mail->Timeout = 15;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom((string)env('MAIL_FROM'), (string)env('MAIL_FROM_NAME', 'Oh My Gracious'));
        $mail->addAddress($to);
        $mail->Subject = $subject;
        if ($html !== null) { $mail->isHTML(true); $mail->Body = $html; $mail->AltBody = $body; } else { $mail->Body = $body; }
        return $mail->send();
    } catch (Throwable $e) {
        // Do not log message bodies or tokens.
        error_log('SMTP delivery failed; check server SMTP configuration.');
        return false;
    }
}
