<?php
declare(strict_types=1);
/**
 * Rebuild active future booking_slot claims after upgrading from start-only to duration-aware reservations.
 * Usage: php tools/backfill-duration-slots.php           (dry run)
 *        php tools/backfill-duration-slots.php --apply   (transactional rebuild)
 * Put the salon into maintenance mode before --apply; back up MySQL first.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__.'/../backend/booking-helper.php';
$apply=in_array('--apply',$argv,true);
$locked=false;
try {
    $lock=$conn->query("SELECT GET_LOCK('oh_my_gracious_duration_backfill', 8) AS locked")->fetch_assoc();
    if((int)$lock['locked']!==1)throw new RuntimeException('Unable to acquire migration lock.');
    $locked=true;
    $indexes=$conn->query("SELECT INDEX_NAME,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') columns_list FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_slots' AND NON_UNIQUE=0 GROUP BY INDEX_NAME")->fetch_all(MYSQLI_ASSOC);
    foreach($indexes as $idx){
        if(($idx['columns_list']==='slot_date,slot_time' || $idx['columns_list']==='slot_time,slot_date')){
            throw new RuntimeException('Legacy booking_slots unique date/time constraint found ('.$idx['INDEX_NAME'].'). Change to a unique booking/date/time key first; see OMG_UPDATE_GUIDE.md.');
        }
    }
    $bookings=$conn->query("SELECT id,booking_date,booking_time,total_duration_minutes,status FROM bookings WHERE booking_date>=CURDATE() AND status IN ('Pending','Approved','Checked-in') ORDER BY booking_date,booking_time,id")->fetch_all(MYSQLI_ASSOC);
    $claims=[];$counts=[];$issues=[];$perDateRows=[];
    foreach($bookings as $b){
        $date=(string)$b['booking_date'];
        $covered=occupiedSlotTimes($conn,$date,(string)$b['booking_time'],(int)$b['total_duration_minutes']);
        if(!$covered){$issues[]='Booking #'.$b['id'].' starting '.$date.' '.$b['booking_time'].' cannot fit into active consecutive hours. Staff must resolve it.';continue;}
        if(!isset($perDateRows[$date])){
            $perDateRows[$date]=[];
            foreach(effectiveSlotRows($conn,$date) as $slot) $perDateRows[$date][substr($slot['slot_time'],0,5)]=$slot;
        }
        foreach($covered as $time){
            $key=$date.' '.substr($time,0,5);
            $claims[]=['booking_id'=>(int)$b['id'],'date'=>$date,'time'=>$time];
            $counts[$key]=($counts[$key]??0)+1;
        }
    }
    foreach($counts as $key=>$required){
        [$date,$time]=explode(' ',$key);
        $slot=$perDateRows[$date][$time]??null;
        if(!$slot){$issues[]='Missing active template at '.$key;continue;}
        if($slot['slot_status']==='closed')$issues[]='Hour '.$key.' is CLOSED but '.$required.' active booking(s) need it.';
        if((int)$slot['capacity']<$required)$issues[]='Hour '.$key.' capacity '.(int)$slot['capacity'].' but '.$required.' existing booking(s) need it.';
    }
    echo 'Mode: '.($apply?'APPLY':'DRY RUN').PHP_EOL;
    echo 'Active future bookings: '.count($bookings).PHP_EOL;
    echo 'Required occupied-hour claims: '.count($claims).PHP_EOL;
    echo 'Distinct occupied hours: '.count($counts).PHP_EOL;
    if($issues){foreach($issues as $issue)echo 'BLOCKED: '.$issue.PHP_EOL;throw new RuntimeException('Fix the listed conflicts before applying. No changes committed.');}
    if(!$apply){echo 'PASS: preview only, no database changes. Run with --apply during maintenance after backup.'.PHP_EOL;exit(0);}
    $conn->begin_transaction();
    try {
        // Rebuild claims in one transaction, preserving owner-adjusted capacity/status/reason.
        $conn->query('DELETE FROM booking_slots WHERE slot_date>=CURDATE()');
        $conn->query('UPDATE booking_slot_inventory SET reserved_count=0 WHERE slot_date>=CURDATE()');
        $insert=$conn->prepare('INSERT INTO booking_slots(booking_id,slot_date,slot_time) VALUES (?,?,?)');
        $increment=$conn->prepare('UPDATE booking_slot_inventory SET reserved_count=reserved_count+1 WHERE slot_date=? AND slot_time=? AND status="open" AND reserved_count<capacity');
        foreach($claims as $claim){
            $id=$claim['booking_id'];$date=$claim['date'];$time=$claim['time'];
            // Lock all occupied inventory rows, creating missing ones.
            ensureInventoryRowForUpdate($conn,$date,$time);
            $increment->bind_param('ss',$date,$time);$increment->execute();
            if($increment->affected_rows!==1)throw new RuntimeException('Reservation conflict during migration: '.$date.' '.$time);
            $insert->bind_param('iss',$id,$date,$time);$insert->execute();
        }
        $conn->commit();
        echo 'SUCCESS: duration-aware occupied hours rebuilt. Recheck customer availability now.'.PHP_EOL;
    } catch(Throwable $e){$conn->rollback();throw $e;}
} catch(Throwable $e){fwrite(STDERR, 'ERROR: '.$e->getMessage().PHP_EOL);exit(2);}
finally {if($locked)$conn->query("SELECT RELEASE_LOCK('oh_my_gracious_duration_backfill')");}
