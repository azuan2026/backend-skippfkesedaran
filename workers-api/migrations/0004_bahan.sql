-- Jadual bahan (endpoint dalam Fasa C; Fasa B memerlukannya untuk dashboard).
CREATE TABLE bahan (
  id TEXT PRIMARY KEY,
  cawangan_id TEXT NOT NULL REFERENCES cawangan(id),
  tajuk TEXT NOT NULL,
  jenis TEXT NOT NULL CHECK (jenis IN ('poster','gambar','video','dokumen')),
  keterangan TEXT,
  event_id TEXT REFERENCES events(id) ON DELETE SET NULL,
  tarikh TEXT NOT NULL,                                  -- YYYY-MM-DD
  daerah_id INTEGER NOT NULL REFERENCES daerah(id),
  lokasi_id INTEGER REFERENCES lokasi(id),
  tempat TEXT,
  kebenaran_gambar INTEGER,
  status TEXT NOT NULL DEFAULT 'draf' CHECK (status IN ('draf','menunggu','diluluskan','ditolak')),
  sebab TEXT,
  storage_key TEXT NOT NULL,
  nama_fail TEXT NOT NULL,
  mime TEXT NOT NULL,
  saiz INTEGER NOT NULL,
  upload_id TEXT,
  media_status TEXT NOT NULL DEFAULT 'menunggu',
  thumbnail_key TEXT,
  preview_key TEXT,
  lebar INTEGER,
  tinggi INTEGER,
  durasi REAL,
  bil_paparan INTEGER NOT NULL DEFAULT 0,
  bil_muat_turun INTEGER NOT NULL DEFAULT 0,
  dimuat_naik_oleh TEXT NOT NULL REFERENCES users(id),
  disemak_oleh TEXT REFERENCES users(id),
  disemak_pada TEXT,
  dihantar_pada TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  deleted_at TEXT
);
CREATE INDEX bahan_cawangan_status_tarikh ON bahan(cawangan_id, status, tarikh);
CREATE INDEX bahan_event ON bahan(event_id);
CREATE INDEX bahan_pemuat ON bahan(dimuat_naik_oleh);

CREATE TABLE bahan_pegawai (
  bahan_id TEXT NOT NULL REFERENCES bahan(id) ON DELETE CASCADE,
  user_id TEXT NOT NULL REFERENCES users(id),
  PRIMARY KEY (bahan_id, user_id)
);

CREATE TABLE bahan_kategori (
  bahan_id TEXT NOT NULL REFERENCES bahan(id) ON DELETE CASCADE,
  kategori_bahan_id INTEGER NOT NULL REFERENCES kategori_bahan(id),
  PRIMARY KEY (bahan_id, kategori_bahan_id)
);

CREATE TABLE bahan_akses (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  bahan_id TEXT NOT NULL REFERENCES bahan(id) ON DELETE CASCADE,
  user_id TEXT NOT NULL REFERENCES users(id),
  jenis TEXT NOT NULL,
  created_at TEXT NOT NULL
);
CREATE INDEX bahan_akses_bahan_jenis ON bahan_akses(bahan_id, jenis);
