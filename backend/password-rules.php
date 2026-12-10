<?php
declare(strict_types=1);
/**
 * One password policy for every form (registration, change, reset, staff).
 * js/password-strength.js shows the same rules live; keep the two in step.
 */
const OMG_PASSWORD_MIN_CUSTOMER = 8;
const OMG_PASSWORD_MIN_STAFF = 12;
const OMG_PASSWORD_MAX = 72; // bcrypt only uses the first 72 bytes

function passwordMinLengthForRole(?string $role): int
{
    return in_array($role, ['admin', 'super_admin', 'technician'], true) ? OMG_PASSWORD_MIN_STAFF : OMG_PASSWORD_MIN_CUSTOMER;
}

/** Keys of the rules the password fails: length, max, upper, lower, number, special. */
function passwordRuleFailures(string $password, int $minLength): array
{
    $fail = [];
    if (strlen($password) < $minLength) $fail[] = 'length';
    if (strlen($password) > OMG_PASSWORD_MAX) $fail[] = 'max';
    if (!preg_match('/[A-Z]/', $password)) $fail[] = 'upper';
    if (!preg_match('/[a-z]/', $password)) $fail[] = 'lower';
    if (!preg_match('/[0-9]/', $password)) $fail[] = 'number';
    if (!preg_match('/[^A-Za-z0-9]/', $password)) $fail[] = 'special';
    return $fail;
}

function passwordMeetsRules(string $password, int $minLength): bool
{
    return passwordRuleFailures($password, $minLength) === [];
}

function passwordRulesSentence(int $minLength): string
{
    return 'Use ' . $minLength . '–' . OMG_PASSWORD_MAX . ' characters with an uppercase letter, a lowercase letter, a number and a special character.';
}
