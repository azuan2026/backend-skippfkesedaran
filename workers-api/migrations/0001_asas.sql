-- Fasa A: cawangan, pengguna, peranan, sesi, data rujukan, audit log.
-- Masa disimpan sebagai teks ISO-8601 UTC (cth. 2026-12-11T08:00:00.000Z).

CREATE TABLE cawangan (
  id TEXT PRIMARY KEY,
  nama TEXT NOT NULL,
  negeri TEXT NOT NULL,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now'))
);

-- Tiada kata laluan: log masuk melalui Google sahaja.
CREATE TABLE users (
  id TEXT PRIMARY KEY,                       -- ULID
  name TEXT NOT NULL,
  email TEXT NOT NULL UNIQUE,
  google_id TEXT UNIQUE,
  avatar TEXT,
  status TEXT NOT NULL DEFAULT 'menunggu' CHECK (status IN ('menunggu','aktif','nyahaktif')),
  jawatan TEXT,
  gred TEXT,
  cawangan_id TEXT REFERENCES cawangan(id),
  email_verified_at TEXT,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now'))
);
CREATE INDEX users_status ON users(status);

CREATE TABLE user_roles (
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  role TEXT NOT NULL CHECK (role IN ('superadmin','penyelaras','pengurus_stor','pegawai')),
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
  PRIMARY KEY (user_id, role)
);

-- id = SHA-256 (hex) token dalam cookie; token asal tidak disimpan.
CREATE TABLE sessions (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  ip TEXT,
  user_agent TEXT,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
  last_activity INTEGER NOT NULL           -- saat epoch
);
CREATE INDEX sessions_user ON sessions(user_id);
CREATE INDEX sessions_last_activity ON sessions(last_activity);

CREATE TABLE jenis_event (id INTEGER PRIMARY KEY AUTOINCREMENT, nama TEXT NOT NULL, aktif INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')), updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')));
CREATE TABLE daerah (id INTEGER PRIMARY KEY AUTOINCREMENT, nama TEXT NOT NULL, aktif INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')), updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')));
CREATE TABLE kategori_bahan (id INTEGER PRIMARY KEY AUTOINCREMENT, nama TEXT NOT NULL, aktif INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')), updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')));
CREATE TABLE kategori_inventori (id INTEGER PRIMARY KEY AUTOINCREMENT, nama TEXT NOT NULL, aktif INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')), updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')));
CREATE TABLE lokasi (id INTEGER PRIMARY KEY AUTOINCREMENT, nama TEXT NOT NULL, aktif INTEGER NOT NULL DEFAULT 1,
  daerah_id INTEGER REFERENCES daerah(id), alamat TEXT,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')), updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')));

-- Append-only: trigger menghalang UPDATE/DELETE.
CREATE TABLE audit_logs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id TEXT REFERENCES users(id) ON DELETE SET NULL,
  tindakan TEXT NOT NULL,
  entiti TEXT NOT NULL,
  entiti_id TEXT,
  data TEXT,                                 -- JSON
  ip TEXT,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now'))
);
CREATE INDEX audit_logs_tindakan ON audit_logs(tindakan);
CREATE INDEX audit_logs_created ON audit_logs(created_at);
CREATE TRIGGER audit_logs_tiada_ubah BEFORE UPDATE OF tindakan, entiti, entiti_id, data, ip, created_at ON audit_logs
BEGIN SELECT RAISE(ABORT, 'Audit log tidak boleh diubah.'); END;
CREATE TRIGGER audit_logs_tiada_padam BEFORE DELETE ON audit_logs
BEGIN SELECT RAISE(ABORT, 'Audit log tidak boleh dipadam.'); END;
