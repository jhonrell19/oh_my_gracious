<?php
declare(strict_types=1);
/** Optional additions: the original application continues before migration. */
function facultyReady($conn): bool {
    static $ready;
    if ($ready !== null) return $ready;
    if (!($conn instanceof PgMysqliConnection)) return $ready=false;
    return $ready=omgTableExists($conn,'faculty_booking_terms');
}
function facultyQuery($conn,string $sql,array $args=[]): array {
    $s=$conn->prepare($sql);
    if($args){$types='';foreach($args as $v)$types.=is_int($v)?'i':'s';$s->bind_param($types,...$args);}
    $s->execute();return $s->get_result()->fetch_all(MYSQLI_ASSOC);
}
function requireSalonStaff(): void {
    requireLogin();
    if(!isRegularAdmin()&&!isSuperAdmin()){http_response_code(403);exit('Access denied.');}
}
/** Appointment actions belong to the front desk. The owner can view appointments but not change them. */
function requireFrontDesk(): void {
    requireLogin();
    if(isSuperAdmin())redirectTo('admin-bookings.php?error='.urlencode('The owner view is read-only. The front desk handles appointment actions.'));
    if(!isRegularAdmin()){http_response_code(403);exit('Access denied.');}
}
function depositCents(int $total,int $configured): int { return max(0,min($total,$configured)); }
/** Booking terms loaded in advance for a list of bookings (one query instead of one per row). */
function &bookingTermsCache(): array { static $c = []; return $c; }
function bookingTermsPrefetch($conn,array $ids): void {
    $ids=array_values(array_unique(array_map('intval',$ids))); if(!$ids||!facultyReady($conn))return;
    $c=&bookingTermsCache(); foreach($ids as $i)$c[$i]=null;
    foreach(facultyQuery($conn,'SELECT * FROM faculty_booking_terms WHERE booking_id IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids) as $r)$c[(int)$r['booking_id']]=$r;
}
function bookingTerms($conn,int $id): ?array {
    $c=&bookingTermsCache(); if(array_key_exists($id,$c))return $c[$id];
    if(!facultyReady($conn))return null;
    return facultyQuery($conn,'SELECT * FROM faculty_booking_terms WHERE booking_id=?',[$id])[0]??null;
}
function paymentMode($conn,int $id,string $gateway): string {
    $t=bookingTerms($conn,$id);
    return $t['payment_mode']??($gateway==='manual'?'live':'unknown');
}
function technicianSchedulingEnabled($conn): bool {
    return facultyReady($conn)&&getSetting($conn,'technician_scheduling_enabled','0')==='1';
}
/** Half-open intervals allow adjacent appointments but never overlaps. */
function intervalsOverlap(int $start,int $end,int $otherStart,int $otherEnd): bool {
    return $start<$otherEnd && $end>$otherStart;
}
function technicianAvailable($conn,int $tech,string $date,string $time,int $duration,int $exclude=0): bool {
    $person=facultyQuery($conn,"SELECT id FROM technicians WHERE id=? AND status='active'",[$tech]);
    if(!$person)return false;
    // Approved leave blocks the whole day, whatever the working hours say.
    require_once __DIR__.'/technician-helper.php';
    $startMin=hm2min($time);
    if(leaveOverlaps($conn,$tech,$date,$startMin,$startMin+max(60,$duration)))return false;
    $start=strtotime($date.' '.$time);$end=$start+max(60,$duration)*60;
    $windows=facultyQuery($conn,'SELECT start_time,end_time FROM technician_work_windows WHERE technician_id=? AND work_date=?',[$tech,$date]);
    $covered=false;
    foreach($windows as $w){if($start>=strtotime($date.' '.$w['start_time'])&&$end<=strtotime($date.' '.$w['end_time']))$covered=true;}
    if(!$covered)return false;
    $bookings=facultyQuery($conn,"SELECT b.id,b.booking_time,b.total_duration_minutes FROM technician_assignments a JOIN bookings b ON b.id=a.booking_id WHERE a.technician_id=? AND b.booking_date=? AND b.status IN ('Pending','Approved','Checked-in') AND b.id<>?",[$tech,$date,$exclude]);
    foreach($bookings as $b){$other=strtotime($date.' '.$b['booking_time']);if(intervalsOverlap($start,$end,$other,$other+max(60,(int)$b['total_duration_minutes'])*60))return false;}
    return true;
}
/** Call within the booking transaction. All schedule writes take the same technician lock. */
function assignTechnician($conn,int $bookingId,int $tech,string $date,string $time,int $duration): void {
    facultyQuery($conn,'SELECT id FROM technicians WHERE id=? FOR UPDATE',[$tech]);
    $previous=assignedTechnician($conn,$bookingId);
    if(!technicianAvailable($conn,$tech,$date,$time,$duration,$bookingId))throw new RuntimeException('The technician is unavailable during this appointment. Choose another time or technician.');
    $s=$conn->prepare('INSERT INTO technician_assignments(booking_id,technician_id) VALUES (?,?) ON CONFLICT (booking_id) DO UPDATE SET technician_id=EXCLUDED.technician_id');
    $s->bind_param('ii',$bookingId,$tech);$s->execute();
    if($previous!==$tech){
        require_once __DIR__.'/technician-helper.php';
        $summary=bookingSummaryForTech($conn,$bookingId);
        notifyTechnicianOfBooking($conn,$bookingId,'New appointment assigned',$summary.'.',$tech);
        if($previous>0)notifyTechnicianOfBooking($conn,$bookingId,'Appointment moved to another technician',$summary.' is no longer assigned to you.',$previous);
        try{$r=$conn->prepare('DELETE FROM technician_reminders WHERE booking_id=?');$r->bind_param('i',$bookingId);$r->execute();}catch(Throwable $ignored){}
    }
}
function assignedTechnician($conn,int $id): int {
    if(!facultyReady($conn))return 0;
    return (int)(facultyQuery($conn,'SELECT technician_id FROM technician_assignments WHERE booking_id=?',[$id])[0]['technician_id']??0);
}
/** Unknown historical online modes are deliberately excluded from live totals. */
function reportPaymentRows($conn,string $from,string $to,string $mode='live'): array {
    require_once __DIR__.'/payment-integrity.php';
    $join=facultyReady($conn)?' LEFT JOIN faculty_booking_terms f ON f.booking_id=b.id ':'';
    $extra=facultyReady($conn)?",f.payment_mode,f.balance_paid_cents,f.balance_paid_at":",NULL AS payment_mode,0 AS balance_paid_cents,NULL AS balance_paid_at";
    $rows=facultyQuery($conn,"SELECT p.booking_id,p.amount,p.paid_at,p.status,p.gateway,p.method,p.reference_number,p.verified_by,b.amount service_total,b.status booking_status,b.full_name".$extra." FROM payments p JOIN bookings b ON b.id=p.booking_id".$join." WHERE p.status='Paid' AND ((p.paid_at>=? AND p.paid_at<?)".(facultyReady($conn)?' OR (f.balance_paid_at>=? AND f.balance_paid_at<?))':')'),facultyReady($conn)?[$from,$to,$from,$to]:[$from,$to]);
    return array_values(array_filter($rows,fn($r)=>($r['payment_mode']??($r['gateway']==='manual'?'live':'unknown'))===$mode&&($mode==='unknown'||paymentIsVerified($conn,$r,$mode==='test'))));
}
function collectedInRange(array $r,string $from,string $to): float {
    $total=($r['paid_at']>=$from&&$r['paid_at']<$to)?(float)$r['amount']:0;
    if($r['balance_paid_at']!==null&&$r['balance_paid_at']>=$from&&$r['balance_paid_at']<$to)$total+=(int)$r['balance_paid_cents']/100;
    return $total;
}
