-- Reason shown to the customer when the salon rejects or cancels a booking. Additive.
BEGIN;
SET LOCAL search_path TO omg_staging, pg_catalog;
ALTER TABLE bookings ADD COLUMN IF NOT EXISTS status_reason text CHECK (status_reason IS NULL OR char_length(status_reason) <= 300);
COMMIT;
