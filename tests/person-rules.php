<?php
// Names, mobile numbers and hands/feet choices (panel revisions). No database needed.
declare(strict_types=1);
require_once __DIR__ . '/../backend/person-rules.php';
require_once __DIR__ . '/../backend/service-area.php';
$n = 0; $fail = 0;
function same($got, $want, string $what): void { global $n, $fail; $n++; if ($got !== $want) { $fail++; fwrite(STDERR, "FAIL: $what (got " . var_export($got, true) . ")\n"); } }
$names = fn(string $f, string $m, string $l, string $s) => readNameParts(['first_name' => $f, 'middle_name' => $m, 'last_name' => $l, 'name_suffix' => $s]);
same($names('Juan', 'Reyes', 'Dela Cruz', 'Jr.')[0]['full'], 'Juan Reyes Dela Cruz Jr.', 'all four parts');
same($names('Ana', '', 'Santos', '')[0]['full'], 'Ana Santos', 'middle name and suffix are optional');
same($names('Ma. Teresa', '', 'Peña-Go', '')[1], null, 'periods, ñ and hyphens allowed');
same($names('Ana', '123', 'Santos', '')[1] !== null, true, 'numbers in middle name refused');
same($names('Ana', '', 'Santos', 'King')[1] !== null, true, 'unknown suffix refused');
same($names('<b>', '', 'Santos', '')[1] !== null, true, 'markup refused');
same(guessNameParts('Juan Dela Cruz Jr'), ['first' => 'Juan Dela', 'middle' => '', 'last' => 'Cruz', 'suffix' => 'Jr.'], 'old accounts get a guess to correct');
same(guessNameParts('Madonna')['first'], 'Madonna', 'single name');
foreach (['09171234567', '+63 917 123 4567', '639171234567', '0917-123-4567'] as $ok) same(mobileNumberProblem($ok), null, "$ok accepted");
foreach (['', '0917123456', '091712345678', '08171234567', '12345678901', '0917abc4567', '09999999999', '09170000000', '09123456789'] as $bad) same(mobileNumberProblem($bad) !== null, true, "'$bad' refused");
same(localPhone('+639171234567'), '09171234567', 'saved number shown the way it is typed');
$svc = fn(int $id, string $name, string $cat, ?string $area) => ['id' => $id, 'service_name' => $name, 'category' => $cat, 'body_area' => $area];
same(serviceGroupLabel($svc(1, 'Gel Manicure', 'Nails', 'hands')), 'Hands: manicure', 'manicure group');
same(serviceGroupLabel($svc(2, 'Gel Pedicure', 'Nails', 'feet')), 'Feet: pedicure', 'pedicure group');
same(serviceArea($svc(3, 'Lash Lift', 'Lashes', null)), '', 'other services have no hands/feet');
$picked = applyServiceAreas([$svc(2, 'Gel Pedicure', 'Nails', 'feet'), $svc(4, 'French Tip', 'Nail Art Add-ons', null)], [4 => 'feet']);
same(array_column($picked, 'service_name'), ['Gel Pedicure', 'French Tip (feet)'], 'choice is written on the booking');
try { applyServiceAreas([$svc(4, 'French Tip', 'Nail Art Add-ons', null)], []); same(false, true, 'missing choice refused'); } catch (DomainException $e) { same(true, true, 'missing choice refused'); }
if ($fail) { fwrite(STDERR, "$fail of $n person rules failed\n"); exit(1); }
echo "PASS: $n person and service rules\n";
