-- Sign-in sessions kept in the database so deploys and restarts do not sign everyone out.
CREATE TABLE IF NOT EXISTS omg_staging.php_sessions (
  id text PRIMARY KEY,               -- SHA-256 of the session id, never the id itself
  data text NOT NULL,
  updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS php_sessions_updated_idx ON omg_staging.php_sessions(updated_at);
ALTER TABLE omg_staging.php_sessions ENABLE ROW LEVEL SECURITY;
