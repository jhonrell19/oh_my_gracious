-- Run right after the new code is live (PayMongo and Pay at Salon removed).
-- Unpaid bookings that were waiting on PayMongo, or marked to be paid at the salon, can now be paid with PayPal or QR Ph.
SET search_path = omg_staging;
BEGIN;
WITH moved AS (
  UPDATE payments p SET gateway='manual', method='Online', status='To Pay', reference_number=''
  FROM bookings b
  WHERE b.id=p.booking_id AND b.booking_source='customer' AND b.status IN ('Pending','Approved')
    AND ((p.gateway='paymongo' AND p.status='Pending Online Payment') OR (p.gateway='manual' AND p.method='Cash' AND p.status='To Pay'))
  RETURNING p.booking_id)
UPDATE bookings SET payment_method='Online', payment_status='To Pay', payment_reference='' WHERE id IN (SELECT booking_id FROM moved);
COMMIT;
