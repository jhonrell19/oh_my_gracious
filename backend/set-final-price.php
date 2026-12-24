<?php
declare(strict_types=1);
/*
 * Front desk: set the final price of a booking that has a price-range service.
 * The customer paid the starting price online; anything above it becomes a balance that the
 * receptionist records with "Record balance" (backend/record-balance.php).
 */
require_once __DIR__.'/authorization.php';require_once __DIR__.'/db.php';require_once __DIR__.'/csrf.php';require_once __DIR__.'/faculty.php';requireFrontDesk();verifyCsrf();
$id=(int)($_POST['booking_id']??0);$raw=trim((string)($_POST['final_price']??''));
try{
 if(!facultyReady($conn))throw new DomainException('Balance tracking is unavailable.');
 if(!preg_match('/^\d{1,6}(\.\d{1,2})?$/',$raw))throw new DomainException('Enter the final price as a number, like 250 or 250.50.');
 $final=(int)round((float)$raw*100);
 $conn->begin_transaction();
 $b=facultyQuery($conn,'SELECT id,status,amount,amount_is_estimate FROM bookings WHERE id=? FOR UPDATE',[$id])[0]??null;
 $p=facultyQuery($conn,'SELECT * FROM payments WHERE booking_id=? FOR UPDATE',[$id])[0]??null;
 $terms=facultyQuery($conn,'SELECT * FROM faculty_booking_terms WHERE booking_id=? FOR UPDATE',[$id])[0]??null;
 if(!$b||!$p||!$terms||empty($b['amount_is_estimate']))throw new DomainException('This booking already has a final price.');
 if($p['status']!=='Paid'||!in_array($b['status'],['Approved','Checked-in'],true))throw new DomainException('Set the final price after the customer has paid online and before the visit is completed.');
 $start=(int)round((float)$b['amount']*100);
 // Highest total the menu allows: each range-priced service at its maximum.
 $room=(int)round((float)(facultyQuery($conn,"SELECT COALESCE(SUM(s.price_max-s.price),0) room FROM booking_items i JOIN services s ON s.id=i.service_id WHERE i.booking_id=? AND s.pricing_type='range' AND s.price_max>s.price",[$id])[0]['room'])*100);
 if($final<$start||$final>$start+$room)throw new DomainException('The final price must be from PHP '.number_format($start/100,2).' to PHP '.number_format(($start+$room)/100,2).'.');
 facultyQuery($conn,'UPDATE bookings SET amount=?,amount_is_estimate=0 WHERE id=?',[number_format($final/100,2,'.',''),$id]);
 facultyQuery($conn,'UPDATE faculty_booking_terms SET total_centavos=? WHERE booking_id=?',[$final,$id]);
 audit($conn,'booking_final_price','booking',$id,['from_centavos'=>$start,'to_centavos'=>$final]);
 $conn->commit();
 redirectTo('admin-bookings.php?updated=1');
}catch(Throwable $e){$conn->rollback();error_log('Final price: '.get_class($e));redirectTo('admin-bookings.php?error='.urlencode($e instanceof DomainException?$e->getMessage():'The final price could not be saved. Try again.'));}
