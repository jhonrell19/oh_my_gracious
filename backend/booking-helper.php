<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/booking-schedule-rules.php';

function loadServicesByIds(mysqli|PgMysqliConnection $conn, array $ids, bool $forUpdate=false): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));
    if (!$ids) return [];
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids));
    $sql = "SELECT id,service_name,category,price,price_max,pricing_type,duration_minutes,booking_availability,unavailable_reason FROM services WHERE status='active' AND id IN ($placeholders)" . ($forUpdate ? " FOR UPDATE" : "");
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$ids);
    $stmt->execute();
    $rows = [];
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    return $rows;
}

function selectedServicesAreBookable(array $services): bool
{
    foreach ($services as $service) {
        if (($service['booking_availability'] ?? 'available') !== 'available') return false;
    }
    return true;
}

function normalizeServiceQuantities(array $services, array $rawQuantities): array
{
    $out = [];
    foreach ($services as $service) {
        $id = (int)$service['id'];
        $quantity = 1;

        if (($service['pricing_type'] ?? 'fixed') === 'per_nail') {
            $raw = $rawQuantities[$id] ?? $rawQuantities[(string)$id] ?? 1;
            $quantity = max(1, min(10, (int)$raw));
        }

        $out[$id] = $quantity;
    }

    return $out;
}

function bookingTotals(array $services, array $quantities = []): array
{
    $amount = 0.0;
    $duration = 0;
    $estimated = false;

    foreach ($services as $service) {
        $id = (int)$service['id'];
        $pricingType = (string)($service['pricing_type'] ?? 'fixed');
        $quantity = $pricingType === 'per_nail'
            ? max(1, min(10, (int)($quantities[$id] ?? 1)))
            : 1;

        $amount += (float)$service['price'] * $quantity;
        $duration += max(0, (int)$service['duration_minutes']) * $quantity;

        if ($pricingType === 'range') {
            $estimated = true;
        }
    }

    return [
        'amount' => $amount,
        'duration' => $duration,
        'estimated' => $estimated,
    ];
}

function bookingServiceSummary(array $services, array $quantities = []): string
{
    $parts = [];

    foreach ($services as $service) {
        $id = (int)$service['id'];
        $quantity = (($service['pricing_type'] ?? 'fixed') === 'per_nail')
            ? max(1, min(10, (int)($quantities[$id] ?? 1)))
            : 1;

        $label = (string)$service['service_name'];
        if ($quantity > 1) {
            $label .= ' x' . $quantity;
        }

        $parts[] = $label;
    }

    return implode(', ', $parts);
}

function validBookingDate(mysqli|PgMysqliConnection $conn, string $date): bool
{
    $parsed = DateTime::createFromFormat('Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) return false;
    $today = new DateTime('today');
    $max = (clone $today)->modify('+' . max(1, (int)getSetting($conn, 'booking_days_ahead', '90')) . ' days');
    return $parsed >= $today && $parsed <= $max;
}

function normalizeSlotTime(string $time): string
{
    if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($time), $m)) return '';
    $h=(int)$m[1];$min=(int)$m[2];
    if($h<0||$h>23||$min<0||$min>59)return '';
    return sprintf('%02d:%02d:00',$h,$min);
}

function bookingSlotTemplates(mysqli|PgMysqliConnection $conn, bool $activeOnly=true): array
{
    $sql='SELECT id,slot_time,period,default_capacity,status,display_order FROM booking_time_slots';
    if($activeOnly)$sql.=" WHERE status='active'";
    $sql.=' ORDER BY display_order,slot_time';
    return $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
}

function effectiveSlotRows(mysqli|PgMysqliConnection $conn, string $date): array
{
    $stmt=$conn->prepare("SELECT t.id,t.slot_time,t.period,t.default_capacity,t.status template_status,t.display_order,
        COALESCE(i.capacity,t.default_capacity) capacity,
        COALESCE(i.status,'open') slot_status,
        COALESCE(i.reason,'') reason,
        COALESCE(i.reserved_count,0) reserved_count
        FROM booking_time_slots t
        LEFT JOIN booking_slot_inventory i ON i.slot_date=? AND i.slot_time=t.slot_time
        WHERE t.status='active'
        ORDER BY t.display_order,t.slot_time");
    $stmt->bind_param('s',$date);$stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

/** The appointment grid is hourly; gaps (e.g. lunch) are not bookable. */
function bookingSlotMinutes(mysqli|PgMysqliConnection $conn): int
{
    $slots = bookingSlotTemplates($conn, false);
    $minutes = [];
    foreach ($slots as $slot) $minutes[] = (int)substr($slot['slot_time'], 0, 2)*60+(int)substr($slot['slot_time'], 3, 2);
    sort($minutes);
    $deltas = [];
    for ($i=1; $i<count($minutes); $i++) if ($minutes[$i]>$minutes[$i-1]) $deltas[]=$minutes[$i]-$minutes[$i-1];
    return $deltas ? max(15, min(120, min($deltas))) : 60;
}

/** Every active slot touched by a service must be reserved; never span an inactive gap. */
function occupiedSlotTimes(mysqli|PgMysqliConnection $conn, string $date, string $start, int $durationMinutes): array
{
    $active=[];
    foreach (bookingSlotTemplates($conn, true) as $row) $active[]=$row['slot_time'];
    return coveredTimesForDuration($active, $start, $durationMinutes, bookingSlotMinutes($conn));
}

function candidateStartTimes(mysqli|PgMysqliConnection $conn, string $date, int $durationMinutes=60): array
{
    $rows=effectiveSlotRows($conn,$date);$out=[];$lookup=[];
    $interval=bookingSlotMinutes($conn);
    $activeTimes=array_column(bookingSlotTemplates($conn,true),'slot_time');
    foreach ($rows as $r) $lookup[substr((string)$r['slot_time'],0,5)]=$r;
    foreach($rows as $row){
        $coverage=coveredTimesForDuration($activeTimes,(string)$row['slot_time'],$durationMinutes,$interval);
        $isPast=$date===date('Y-m-d') && strtotime($date.' '.$row['slot_time'])<=time();
        $remaining=50;$reason='';
        if (!$coverage) {$reason='not_enough_time';$remaining=0;}
        foreach ($coverage as $part){
            $covered=$lookup[substr($part,0,5)]??null;
            if (!$covered || $covered['slot_status']==='closed') {$reason='closed';$remaining=0;break;}
            $left=max(0,(int)$covered['capacity']-(int)$covered['reserved_count']);
            $remaining=min($remaining,$left);
            if ($left===0) $reason='full';
        }
        if ($isPast) $reason='passed';
        $label=date('g:i A',strtotime((string)$row['slot_time']));
        if($reason==='passed')$label.=' — Time passed';
        elseif($reason==='not_enough_time')$label.=' — Not enough service time';
        elseif($reason==='closed')$label.=' — Closed during service';
        elseif($reason==='full')$label.=' — Fully booked during service';
        else $label.=' — '.$remaining.' slot'.($remaining===1?'':'s').' left';
        $out[]=[
            'value'=>substr((string)$row['slot_time'],0,5),
            'label'=>$label,'period'=>(string)$row['period'],
            'capacity'=>(int)$row['capacity'],'reserved'=>(int)$row['reserved_count'],
            'remaining'=>$remaining,'status'=>$reason?:'available',
            'reason'=>$reason,'available'=>$reason==='',
            'reserved_hours'=>count($coverage),
            'end_time'=>date('g:i A',strtotime($date.' '.$row['slot_time'].' +'.max(1,$durationMinutes).' minutes')),
        ];
    }
    return $out;
}

function ensureInventoryRowForUpdate(mysqli|PgMysqliConnection $conn,string $date,string $time): array
{
    $time=normalizeSlotTime($time);
    if($time==='')throw new RuntimeException('Invalid time slot.');
    $template=$conn->prepare("SELECT slot_time,default_capacity,status FROM booking_time_slots WHERE slot_time=? LIMIT 1");
    $template->bind_param('s',$time);$template->execute();$t=$template->get_result()->fetch_assoc();
    if(!$t||$t['status']!=='active')throw new RuntimeException('This time slot is not active.');
    $capacity=max(1,(int)$t['default_capacity']);
    $insert=$conn->prepare("INSERT IGNORE INTO booking_slot_inventory(slot_date,slot_time,capacity,status,reserved_count) VALUES (?,?,?,'open',0)");
    $insert->bind_param('ssi',$date,$time,$capacity);$insert->execute();
    $lock=$conn->prepare('SELECT slot_date,slot_time,capacity,status,reason,reserved_count FROM booking_slot_inventory WHERE slot_date=? AND slot_time=? FOR UPDATE');
    $lock->bind_param('ss',$date,$time);$lock->execute();$row=$lock->get_result()->fetch_assoc();
    if(!$row)throw new RuntimeException('Time slot inventory could not be prepared.');
    return $row;
}

function reserveCapacitySlot(mysqli|PgMysqliConnection $conn,string $date,string $time,int $bookingId,int $durationMinutes=60): void
{
    $time=normalizeSlotTime($time);
    if($date===date('Y-m-d') && strtotime($date.' '.$time)<=time())throw new RuntimeException('That appointment time has already passed.');
    $covered=occupiedSlotTimes($conn,$date,$time,$durationMinutes);
    if (!$covered) throw new RuntimeException('Not enough continuous appointment time for the selected services. Choose an earlier start.');
    // Lock in chronological order so concurrent bookings cannot oversell an occupied hour.
    foreach($covered as $occupiedTime){
        $row=ensureInventoryRowForUpdate($conn,$date,$occupiedTime);
        if($row['status']==='closed')throw new RuntimeException('A required hour is closed by the salon.');
        if((int)$row['reserved_count']>=(int)$row['capacity'])throw new RuntimeException('A required hour is already fully booked.');
        $u=$conn->prepare('UPDATE booking_slot_inventory SET reserved_count=reserved_count+1 WHERE slot_date=? AND slot_time=?');
        $u->bind_param('ss',$date,$occupiedTime);$u->execute();
        $s=$conn->prepare('INSERT INTO booking_slots(booking_id,slot_date,slot_time) VALUES (?,?,?)');
        $s->bind_param('iss',$bookingId,$date,$occupiedTime);$s->execute();
    }
}

function releaseBookingCapacity(mysqli|PgMysqliConnection $conn,int $bookingId): void
{
    $s=$conn->prepare('SELECT slot_date,slot_time FROM booking_slots WHERE booking_id=? FOR UPDATE');
    $s->bind_param('i',$bookingId);$s->execute();$rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach($rows as $row){
        $u=$conn->prepare('UPDATE booking_slot_inventory SET reserved_count=GREATEST(0,reserved_count-1) WHERE slot_date=? AND slot_time=?');
        $u->bind_param('ss',$row['slot_date'],$row['slot_time']);$u->execute();
    }
    $d=$conn->prepare('DELETE FROM booking_slots WHERE booking_id=?');$d->bind_param('i',$bookingId);$d->execute();
}

function slotIsSelectable(mysqli|PgMysqliConnection $conn,string $date,string $time): bool
{
    $needle=substr(normalizeSlotTime($time),0,5);
    foreach(candidateStartTimes($conn,$date) as $slot){if($slot['value']===$needle)return (bool)$slot['available'];}
    return false;
}

/** The default owner-controlled deadline is 15 minutes before start (Manila time). */
function customerCancelDeadline(mysqli|PgMysqliConnection $conn,array $booking): int
{
    $minutes=max(0,min(10080,(int)getSetting($conn,'customer_cancel_cutoff_minutes','15')));
    $start=strtotime((string)$booking['booking_date'].' '.(string)$booking['booking_time']);
    return $start-$minutes*60;
}
function customerCanCancel(mysqli|PgMysqliConnection $conn,array $booking): bool
{
    $minutes=max(0,min(10080,(int)getSetting($conn,'customer_cancel_cutoff_minutes','15')));
    return allowedCustomerCancellation($booking,$minutes,time());
}
