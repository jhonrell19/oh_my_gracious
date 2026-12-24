<?php
declare(strict_types=1);
// Encryption for secrets kept in the database (staff two-factor keys). Config calls this after loading .env.
function encryptionKey(): string {
    $key = base64_decode((string)env('APP_KEY', ''), true);
    if ($key === false || strlen($key) !== 32) throw new RuntimeException('APP_KEY must be a base64-encoded random 32-byte key.');
    return $key;
}
function sealSecret(string $plain, string $context): string {
    $iv=random_bytes(12); $tag='';
    $encrypted=openssl_encrypt($plain,'aes-256-gcm',encryptionKey(),OPENSSL_RAW_DATA,$iv,$tag,$context);
    if ($encrypted===false) throw new RuntimeException('Encryption failed.');
    return base64_encode($iv.$tag.$encrypted);
}
function openSecret(string $encoded, string $context): string {
    $raw=base64_decode($encoded,true);
    if ($raw===false || strlen($raw)<28) throw new RuntimeException('Invalid encrypted settings.');
    $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',encryptionKey(),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),$context);
    if ($plain===false) throw new RuntimeException('Cannot decrypt settings. Restore the original APP_KEY.');
    return $plain;
}
