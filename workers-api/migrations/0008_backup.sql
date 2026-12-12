-- Fasa F: log backup harian D1 → R2 (bucket BACKUP, prefix d1/<tarikh>/).

CREATE TABLE backup_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  tarikh TEXT NOT NULL,                 -- YYYY-MM-DD (MYT)
  prefix TEXT NOT NULL,                 -- d1/<tarikh>/
  status TEXT NOT NULL CHECK (status IN ('diproses','siap','gagal','dibuang')),
  bil_jadual INTEGER NOT NULL DEFAULT 0,
  bil_baris INTEGER NOT NULL DEFAULT 0,
  saiz INTEGER NOT NULL DEFAULT 0,      -- bait dalam R2 (dikira dalam kuota storan akaun)
  mesej TEXT,
  user_id TEXT REFERENCES users(id) ON DELETE SET NULL, -- null = cron
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX backup_log_tarikh ON backup_log(tarikh);
