<?php
require_once __DIR__.'/../backend/faculty.php';
$checks=0;
function check($ok,$label){global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
check(depositCents(150000,50000)===50000,'Deposit deducted');
check(depositCents(30000,50000)===30000,'Total below deposit');
check(depositCents(0,50000)===0,'Zero total');
check(!intervalsOverlap(10,20,20,30),'Adjacent appointments');
check(intervalsOverlap(10,30,20,40),'Overlap rejected');
check(intervalsOverlap(10,40,20,30),'Contained booking rejected');
check(!intervalsOverlap(10,20,30,40),'Separate bookings');
$r=['amount'=>'500.00','paid_at'=>'2026-12-01 12:00:00','balance_paid_cents'=>100000,'balance_paid_at'=>'2026-12-02 12:00:00'];
check(collectedInRange($r,'2026-12-01','2026-12-02')===500.0,'Deposit period only');
check(collectedInRange($r,'2026-12-02','2026-12-03')===1000.0,'Balance period only');
check(collectedInRange($r,'2026-12-01','2026-12-03')===1500.0,'Combined collection');
echo "PASS $checks faculty rule checks\n";
