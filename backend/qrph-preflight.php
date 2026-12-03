<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/db.php';
require_once __DIR__.'/qrph-helper.php';
try {
    $info=['connection_class'=>get_class($conn),'faculty_ready'=>facultyReady($conn),'qr_ready'=>qrphTablesReady($conn)];
    if ($conn instanceof PgMysqliConnection) {
        $info['schema']=$conn->query('SELECT current_schema() AS schema')->fetch_assoc()['schema'];
        $info['tables']=$conn->query("SELECT table_name FROM information_schema.tables WHERE table_schema=current_schema() AND table_name IN ('faculty_booking_terms','payment_claim','payment_qr_code') ORDER BY table_name")->fetch_all(MYSQLI_ASSOC);
    }
    if ($conn instanceof mysqli) {
        $info['version']=$conn->query('SELECT VERSION() v')->fetch_assoc()['v'];
        $info['columns']=$conn->query("SELECT table_name,column_name,column_type FROM information_schema.columns WHERE table_schema=DATABASE() AND ((table_name IN ('users','bookings','payments') AND column_name IN ('id','user_id','booking_id','status','method','payment_method','gateway','account_status','role')) OR table_name='faculty_booking_terms') ORDER BY table_name,ordinal_position")->fetch_all(MYSQLI_ASSOC);
        $info['engines']=$conn->query("SELECT table_name,engine FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('users','bookings','payments')")->fetch_all(MYSQLI_ASSOC);
    }
    echo '[OMG QR READINESS] '.json_encode($info).PHP_EOL;
} catch (Throwable $e) { echo '[OMG QR READINESS] query_failed '.get_class($e).PHP_EOL; }
