-- Read-only keys for wall displays (Arduino / LCD).
-- A device key returns aggregate counts only. It never returns patient data.

CREATE TABLE IF NOT EXISTS device_tokens (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  label TEXT NOT NULL,
  token_hash TEXT NOT NULL UNIQUE,
  facility_id INTEGER REFERENCES facilities(id) ON DELETE CASCADE,
  is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  last_seen_at TEXT
);

CREATE INDEX IF NOT EXISTS idx_device_tokens_hash ON device_tokens(token_hash);
