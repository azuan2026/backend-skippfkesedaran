-- Fasa B: event, pegawai bertugas, laporan, notifikasi.
-- Masa: teks ISO-8601 UTC (toISOString) supaya perbandingan rentetan = perbandingan masa.

CREATE TABLE events (
  id TEXT PRIMARY KEY,                                   -- ULID
  cawangan_id TEXT NOT NULL REFERENCES cawangan(id),
  nama TEXT NOT NULL,
  jenis_event_id INTEGER NOT NULL REFERENCES jenis_event(id),
  mula TEXT NOT NULL,
  tamat TEXT NOT NULL,
  daerah_id INTEGER NOT NULL REFERENCES daerah(id),
  lokasi_id INTEGER REFERENCES lokasi(id),
  tempat TEXT,
  penganjur TEXT,
  sasaran_peserta INTEGER,
  barang_diperlukan TEXT,
  catatan TEXT,
  status TEXT NOT NULL DEFAULT 'cadangan' CHECK (status IN ('cadangan','diluluskan','ditolak','selesai','dibatalkan')),
  sebab TEXT,
  pic_id TEXT NOT NULL REFERENCES users(id),
  dicipta_oleh TEXT NOT NULL REFERENCES users(id),
  disemak_oleh TEXT REFERENCES users(id),
  disemak_pada TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX events_cawangan_mula ON events(cawangan_id, mula);
CREATE INDEX events_status ON events(status);
CREATE INDEX events_pic ON events(pic_id);

CREATE TABLE event_pegawai (
  event_id TEXT NOT NULL REFERENCES events(id) ON DELETE CASCADE,
  user_id TEXT NOT NULL REFERENCES users(id),
  PRIMARY KEY (event_id, user_id)
);
CREATE INDEX event_pegawai_user ON event_pegawai(user_id);

CREATE TABLE event_laporan (
  event_id TEXT PRIMARY KEY REFERENCES events(id) ON DELETE CASCADE,
  peserta_sebenar INTEGER NOT NULL,
  ringkasan TEXT NOT NULL,
  isu TEXT,
  dihantar_oleh TEXT NOT NULL REFERENCES users(id),
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

-- Notifikasi berjadual yang telah dihantar (elak hantar berganda).
CREATE TABLE notifikasi_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  kunci TEXT NOT NULL UNIQUE,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  jenis TEXT NOT NULL,
  created_at TEXT NOT NULL
);

-- Peti keluar notifikasi (setara pemacu emel `log` Laravel). Pelan percuma tiada e-mel keluar;
-- rekod disimpan untuk dihantar kemudian / dipaparkan dalam aplikasi.
CREATE TABLE notifikasi_keluar (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  jenis TEXT NOT NULL,
  subjek TEXT NOT NULL,
  baris TEXT NOT NULL,          -- JSON: senarai perenggan
  url TEXT,
  data TEXT,                    -- JSON: butiran untuk ujian / paparan
  created_at TEXT NOT NULL,
  dihantar_pada TEXT
);
CREATE INDEX notifikasi_keluar_user ON notifikasi_keluar(user_id, created_at);
