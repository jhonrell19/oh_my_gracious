-- GCash "You have received" texts forwarded by TextBee, used to auto-confirm QR Ph payments.
SET search_path TO omg_staging, pg_catalog;
CREATE TABLE IF NOT EXISTS gcash_inbound (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  idempotency_key text NOT NULL UNIQUE,
  sender text NOT NULL,
  message text NOT NULL,
  amount_cents bigint NOT NULL CHECK (amount_cents > 0),
  reference text NOT NULL,
  received_at timestamptz NOT NULL DEFAULT now(),
  claim_id bigint REFERENCES payment_claim(id),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX IF NOT EXISTS gcash_inbound_reference_uq ON gcash_inbound(reference);
CREATE UNIQUE INDEX IF NOT EXISTS gcash_inbound_claim_uq ON gcash_inbound(claim_id) WHERE claim_id IS NOT NULL;
ALTER TABLE gcash_inbound ENABLE ROW LEVEL SECURITY;
