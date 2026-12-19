-- Oh My Gracious: PayPal Checkout orders (one per booking).
-- CREATE only: does not change or erase any existing booking or payment record.
BEGIN;

CREATE TABLE IF NOT EXISTS omg_staging.paypal_orders (
    booking_id integer PRIMARY KEY REFERENCES omg_staging.bookings(id) ON DELETE CASCADE,
    order_id varchar(64) NOT NULL UNIQUE,
    mode varchar(10) NOT NULL CHECK (mode IN ('sandbox', 'live')),
    amount_centavos integer NOT NULL CHECK (amount_centavos > 0),
    status varchar(20) NOT NULL DEFAULT 'CREATED',
    approve_url varchar(500) NOT NULL,
    capture_id varchar(64) NULL UNIQUE,
    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

REVOKE ALL ON TABLE omg_staging.paypal_orders FROM PUBLIC, anon, authenticated;

COMMIT;
