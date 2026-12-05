-- Pay to confirm: customers may report a QR Ph payment for a booking that is still
-- Pending (awaiting salon approval) as well as Approved. Staff verification of that
-- payment then confirms the booking in the application layer.
-- Only the booking-status rule changes; every other guard is identical to 20261202150207.
BEGIN;
SET LOCAL search_path TO omg_staging, pg_catalog;
CREATE OR REPLACE FUNCTION qrph_claim_guard() RETURNS trigger LANGUAGE plpgsql SET search_path=omg_staging,pg_catalog AS $$
DECLARE b record; p record; actor record; expected bigint;
BEGIN
 IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Payment claims cannot be deleted'; END IF;
 SELECT * INTO b FROM bookings WHERE id=NEW.order_id FOR UPDATE;
 SELECT * INTO p FROM payments WHERE booking_id=NEW.order_id FOR UPDATE;
 IF b.id IS NULL OR p.id IS NULL THEN RAISE EXCEPTION 'Booking/payment not found'; END IF;
 SELECT COALESCE((SELECT deposit_centavos FROM faculty_booking_terms WHERE booking_id=b.id),round(b.amount*100)::bigint) INTO expected;
 IF TG_OP='INSERT' THEN
  IF NEW.status<>'submitted' THEN RAISE EXCEPTION 'New claim must be submitted'; END IF;
  IF b.user_id<>NEW.submitted_by OR NOT EXISTS(SELECT 1 FROM users WHERE id=NEW.submitted_by AND role='user' AND account_status='active') THEN RAISE EXCEPTION 'Claim ownership denied'; END IF;
  IF NOT EXISTS(SELECT 1 FROM payment_qr_code WHERE id=1 AND sha256=NEW.qr_sha256) THEN RAISE EXCEPTION 'QR configuration changed'; END IF;
  IF NEW.reported_paid_at>now()+interval '5 minutes' THEN RAISE EXCEPTION 'Payment time is in the future'; END IF;
  NEW.submitted_at=clock_timestamp();
  IF (SELECT count(*) FROM payment_claim WHERE order_id=NEW.order_id AND submitted_at>=now()-interval '24 hours')>=5 THEN RAISE EXCEPTION 'Claim limit reached'; END IF;
 ELSE
  IF ROW(NEW.id,NEW.order_id,NEW.reference_number,NEW.amount_cents,NEW.submitted_by,NEW.submitted_at,NEW.reported_paid_at,NEW.qr_sha256)
     IS DISTINCT FROM ROW(OLD.id,OLD.order_id,OLD.reference_number,OLD.amount_cents,OLD.submitted_by,OLD.submitted_at,OLD.reported_paid_at,OLD.qr_sha256) THEN RAISE EXCEPTION 'Claim core fields are immutable'; END IF;
  IF NOT ((OLD.status='submitted' AND NEW.status IN ('confirmed','rejected')) OR(OLD.status='confirmed' AND NEW.status='reversed')) THEN RAISE EXCEPTION 'Invalid claim transition'; END IF;
  IF NEW.status='reversed' THEN
   IF ROW(NEW.reviewed_by,NEW.reviewed_role,NEW.reviewed_at,NEW.review_note,NEW.provider_reference) IS DISTINCT FROM ROW(OLD.reviewed_by,OLD.reviewed_role,OLD.reviewed_at,OLD.review_note,OLD.provider_reference) THEN RAISE EXCEPTION 'Original review is immutable'; END IF;
   SELECT * INTO actor FROM users WHERE id=NEW.reversed_by;
   NEW.reversed_at=clock_timestamp();
  ELSE
   SELECT * INTO actor FROM users WHERE id=NEW.reviewed_by;
   IF NEW.reviewed_role IS DISTINCT FROM actor.role THEN RAISE EXCEPTION 'Reviewer role mismatch'; END IF;
   NEW.reviewed_at=clock_timestamp();
  END IF;
  IF actor.id IS NULL OR actor.role NOT IN ('admin','super_admin') OR actor.account_status<>'active' THEN RAISE EXCEPTION 'Only active salon staff may review'; END IF;
 END IF;
 -- Every action rechecks the current fee; changed fees require reconciliation first.
 IF (NEW.amount_cents<>expected OR round(p.amount*100)::bigint<>expected OR
    EXISTS(SELECT 1 FROM faculty_booking_terms WHERE booking_id=b.id AND total_centavos<>round(b.amount*100)::bigint)) THEN RAISE EXCEPTION 'Current fee differs from claim'; END IF;
 IF NEW.status IN ('submitted','confirmed') AND (b.status NOT IN ('Pending','Approved') OR b.amount_is_estimate<>0 OR p.status<>'To Pay' OR p.gateway NOT IN ('manual','qrph_staff')) THEN RAISE EXCEPTION 'Booking not eligible for QR payment'; END IF;
 IF NEW.status='reversed' AND (p.status<>'Paid' OR p.method<>'QRPH_VERIFIED' OR p.gateway<>'qrph_staff' OR p.reference_number<>NEW.provider_reference OR EXISTS(SELECT 1 FROM faculty_booking_terms WHERE booking_id=b.id AND balance_paid_cents>0)) THEN RAISE EXCEPTION 'Reconcile current payment/balance before reversal'; END IF;
 RETURN NEW;
END $$;
REVOKE ALL ON FUNCTION qrph_claim_guard() FROM PUBLIC,anon,authenticated;
COMMIT;
