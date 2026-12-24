<?php
declare(strict_types=1);
// Pure validation functions: no database, sessions, or external requests.

/*
 * PAYMENT TEST MODE (hardcoded).
 * Every online charge (PayPal and QR Ph) asks the customer for only this amount,
 * while bookings, payments, receipts and reports keep the ORIGINAL service price.
 * 100 centavos = PHP 1.00. Set to 0 to charge the real price again.
 */
if (!defined('PAYMENT_TEST_CHARGE_CENTAVOS')) define('PAYMENT_TEST_CHARGE_CENTAVOS', 100);

/** Amount actually charged online for a booking whose real amount due is $realCentavos. */
function paymentChargeCentavos(int $realCentavos): int
{
    $flat = (int)PAYMENT_TEST_CHARGE_CENTAVOS;
    return ($flat > 0 && $realCentavos > 0) ? min($flat, $realCentavos) : $realCentavos;
}
