<?php
declare(strict_types=1);
/* Name and mobile number rules shared by registration, My account and staff pages. Pure functions (no database). */

/** Suffixes offered on the forms. */
const OMG_NAME_SUFFIXES = ['Jr.', 'Sr.', 'II', 'III', 'IV', 'V'];

function validNamePart(string $name): bool
{
    return $name !== '' && mb_strlen($name) <= 60 && preg_match('/^[\p{L}\p{M}]+(?:[\x27 .-]{1,2}[\p{L}\p{M}]+)*\.?$/u', $name) === 1;
}

/**
 * Check the four name fields. Returns [parts, error]: parts has first, middle, last, suffix and full
 * ("Ana Reyes Santos Jr."). Middle name and suffix are optional.
 */
function readNameParts(array $in): array
{
    $clean = fn(string $k): string => trim(preg_replace('/\s+/u', ' ', (string)($in[$k] ?? '')) ?? '');
    $p = ['first' => $clean('first_name'), 'middle' => $clean('middle_name'), 'last' => $clean('last_name'), 'suffix' => $clean('name_suffix')];
    if (!validNamePart($p['first']) || !validNamePart($p['last'])) return [$p, 'Please enter a valid first name and last name.'];
    if ($p['middle'] !== '' && !validNamePart($p['middle'])) return [$p, 'Please enter a valid middle name, or leave it blank if you have none.'];
    if ($p['suffix'] !== '' && !in_array($p['suffix'], OMG_NAME_SUFFIXES, true)) return [$p, 'Choose a suffix from the list, or None.'];
    $p['full'] = trim(preg_replace('/\s+/u', ' ', $p['first'] . ' ' . $p['middle'] . ' ' . $p['last'] . ' ' . $p['suffix']) ?? '');
    if (mb_strlen($p['full']) > 150) return [$p, 'That name is too long.'];
    return [$p, null];
}

/** Best guess for accounts made before the name had separate fields; the customer can correct it on My account. */
function guessNameParts(string $full): array
{
    $words = preg_split('/\s+/u', trim($full), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $suffix = '';
    if (count($words) > 2) {
        foreach (OMG_NAME_SUFFIXES as $s) if (strcasecmp(rtrim((string)end($words), '.'), rtrim($s, '.')) === 0) { $suffix = $s; array_pop($words); break; }
    }
    $last = count($words) > 1 ? (string)array_pop($words) : '';
    return ['first' => implode(' ', $words), 'middle' => '', 'last' => $last, 'suffix' => $suffix];
}

/** Saved name fields of a users row, or a guess when they were never filled in. */
function namePartsOf(array $user): array
{
    if (trim((string)($user['first_name'] ?? '')) === '') return guessNameParts((string)($user['full_name'] ?? ''));
    return ['first' => (string)$user['first_name'], 'middle' => (string)($user['middle_name'] ?? ''), 'last' => (string)($user['last_name'] ?? ''), 'suffix' => (string)($user['name_suffix'] ?? '')];
}

/** "+639171234567" shown the way customers type it: "09171234567". */
function localPhone(?string $phone): string
{
    $phone = (string)$phone;
    return preg_match('/^\+639\d{9}$/', $phone) ? '0' . substr($phone, 3) : $phone;
}

/** Why a mobile number cannot be accepted, or null when it is fine. */
function mobileNumberProblem(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') return 'Enter your mobile number.';
    if (preg_match('/[^0-9+\s().-]/', $raw)) return 'Use numbers only.';
    $d = preg_replace('/\D/', '', $raw) ?? '';
    if (str_starts_with($d, '63')) $d = '0' . substr($d, 2);
    if (!str_starts_with($d, '09')) return 'Start with 09, like 09171234567.';
    if (strlen($d) !== 11) return 'Enter all 11 digits. You have ' . strlen($d) . '.';
    $rest = substr($d, 2);
    if (preg_match('/^(\d)\1{8}$/', $rest) || preg_match('/(\d)\1{6}$/', $rest) || in_array($rest, ['123456789', '876543210', '987654321'], true)) return 'That does not look like a real mobile number.';
    return null;
}
