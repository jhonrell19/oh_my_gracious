<?php
declare(strict_types=1);
function qrphReference(string $value,int $min=6,int $max=40): string {
    $value=strtoupper(preg_replace('/[\s-]+/u','',trim($value))??'');
    if(!preg_match('/^[A-Z0-9]{'.$min.','.$max.'}$/D',$value))throw new DomainException('Enter a valid reference: '.$min.'–'.$max.' letters or digits.');
    return $value;
}
function qrphImageMime(string $bytes): string {
    if(strlen($bytes)<12||strlen($bytes)>2097152)throw new DomainException('Upload an image no larger than 2 MB.');
    if(str_starts_with($bytes,"\x89PNG\r\n\x1a\n"))return 'image/png';
    if(str_starts_with($bytes,"\xff\xd8\xff"))return 'image/jpeg';
    if(substr($bytes,0,4)==='RIFF'&&substr($bytes,8,4)==='WEBP')return 'image/webp';
    throw new DomainException('Only PNG, JPEG and WebP images are accepted.');
}
function qrphMayReview(string $role,string $status,string $action): bool {
    return in_array($role,['admin','super_admin'],true)&&(($status==='submitted'&&in_array($action,['confirm','reject'],true))||($status==='confirmed'&&$action==='reverse'));
}
function qrphPaymentStatus(string $action): string {
    return match($action){'confirm'=>'Paid','reverse'=>'To Pay',default=>'To Pay'};
}
function qrphNote(string $note): string {
    $note=trim($note);if(mb_strlen($note)<5||mb_strlen($note)>500)throw new DomainException('Write a review note of 5–500 characters.');return $note;
}

function qrphProviderReference(string $value): string {return qrphReference(str_replace('_','',$value),5,100);}

/**
 * Reads a GCash "you have received" text. Returns ['amount_cents'=>int,'reference'=>digits] or null.
 * Only texts that clearly say money was received are used.
 */
function gcashParseReceived(string $text): ?array {
    $t = preg_replace('/\s+/u', ' ', $text) ?? '';
    if (!preg_match('/\byou (?:have )?received\b/i', $t)) return null;
    if (!preg_match('/received\s+(?:PHP|P|₱)\s?([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu', $t, $a)) return null;
    if (!preg_match('/\bRef(?:erence)?\.?\s*(?:No\.?|Number|#)?\s*:?\s*([0-9][0-9 \-]{4,40}[0-9])/i', $t, $r)) return null;
    $cents = (int)round((float)str_replace(',', '', $a[1]) * 100);
    $ref = preg_replace('/\D/', '', $r[1]) ?? '';
    if ($cents <= 0 || strlen($ref) < 6 || strlen($ref) > 30) return null;
    return ['amount_cents' => $cents, 'reference' => $ref];
}
/** Do the customer's typed reference and the GCash text's reference name the same payment? */
function gcashReferencesMatch(string $customer, string $salon): bool {
    $c = preg_replace('/\D/', '', $customer) ?? ''; $s = preg_replace('/\D/', '', $salon) ?? '';
    if ($c === '' || $s === '') return false;
    if ($c === $s) return true;
    $short = strlen($c) < strlen($s) ? $c : $s; $long = $short === $c ? $s : $c;
    return strlen($short) >= 8 && str_ends_with($long, $short);
}
/** Was this text sent by GCash itself (sender ID), not by a person? */
function gcashTrustedSender(string $sender, string $allowed = 'GCash'): bool {
    $s = strtolower(trim($sender));
    foreach (explode(',', strtolower($allowed)) as $a) { if ($s !== '' && $s === trim($a)) return true; }
    return false;
}
/** TextBee signs "<t>.<raw body>" with HMAC-SHA256; header X-Textbee-Signature: t=<unix>,v1=<hex>. */
function textbeeSignatureValid(string $raw, string $header, string $secret, int $now): bool {
    if ($raw === '' || strlen($secret) < 20) return false;
    $parts = [];
    foreach (explode(',', $header) as $part) { [$k, $v] = array_pad(explode('=', trim($part), 2), 2, ''); $parts[$k] = $v; }
    $t = $parts['t'] ?? '';
    if (!ctype_digit($t) || abs($now - (int)$t) > 300) return false;
    return hash_equals(hash_hmac('sha256', $t.'.'.$raw, $secret), strtolower($parts['v1'] ?? ''));
}
