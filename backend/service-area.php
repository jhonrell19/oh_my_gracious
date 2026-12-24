<?php
declare(strict_types=1);
/*
 * Hands or feet (panel revision: manicure and pedicure must not be mixed up).
 * Nail services belong to 'hands' (manicure), 'feet' (pedicure) or 'either' (nail art, removal, repair):
 * for 'either' the customer says which one, and that choice is written into the service name on the booking.
 */

/** 'hands' | 'feet' | 'either' for nail services, '' for everything else. */
function serviceArea(array $s): string
{
    if (stripos((string)($s['category'] ?? ''), 'nail') === false) return '';
    $a = (string)($s['body_area'] ?? '');
    return in_array($a, ['hands', 'feet'], true) ? $a : 'either';
}

/** Heading the service is listed under on the booking page. */
function serviceGroupLabel(array $s): string
{
    $category = trim((string)($s['category'] ?? '')) ?: 'General';
    if ($category !== 'Nails') return $category;
    return ['hands' => 'Hands: manicure', 'feet' => 'Feet: pedicure', 'either' => 'Nails: hands or feet'][serviceArea($s)];
}

/** Add "(hands)" or "(feet)" to services that can be done on either. Throws when the choice is missing. */
function applyServiceAreas(array $services, array $chosen): array
{
    foreach ($services as &$s) {
        if (serviceArea($s) !== 'either') continue;
        $pick = (string)($chosen[(int)$s['id']] ?? '');
        if (!in_array($pick, ['hands', 'feet'], true)) throw new DomainException('Choose hands or feet for ' . $s['service_name'] . '.');
        $s['service_name'] .= ' (' . $pick . ')';
    }
    return $services;
}
