-- Fasa E: templat dokumen, SKU, jana slide.

CREATE TABLE templat (
  id TEXT PRIMARY KEY,
  cawangan_id TEXT NOT NULL REFERENCES cawangan(id),
  tajuk TEXT NOT NULL,
  kategori TEXT NOT NULL CHECK (kategori IN ('kertas_kerja','surat','borang','lain')),
  keterangan TEXT,
  versi INTEGER NOT NULL DEFAULT 1,
  muat_turun INTEGER NOT NULL DEFAULT 0,
  dicipta_oleh TEXT NOT NULL REFERENCES users(id),
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  deleted_at TEXT
);
CREATE INDEX templat_cawangan_kategori ON templat(cawangan_id, kategori);

CREATE TABLE templat_versi (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  templat_id TEXT NOT NULL REFERENCES templat(id) ON DELETE CASCADE,
  versi INTEGER NOT NULL,
  storage_key TEXT NOT NULL,
  nama_fail TEXT NOT NULL,
  mime TEXT NOT NULL,
  saiz INTEGER NOT NULL,
  catatan TEXT,
  user_id TEXT NOT NULL REFERENCES users(id),
  created_at TEXT NOT NULL,
  UNIQUE (templat_id, versi)
);

-- SKU (Sasaran Kerja Utama): petunjuk boleh dikonfigurasi & sasaran tahunan.
CREATE TABLE sku_petunjuk (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  cawangan_id TEXT NOT NULL,
  kod TEXT NOT NULL,
  nama TEXT NOT NULL,
  formula TEXT NOT NULL CHECK (formula IN ('event_pic','event_terlibat','peserta_pic','bahan_dihasilkan')),
  jenis_event_id INTEGER REFERENCES jenis_event(id),
  jenis_bahan TEXT CHECK (jenis_bahan IN ('poster','gambar','video','dokumen')),
  susunan INTEGER NOT NULL DEFAULT 0,
  aktif INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  UNIQUE (cawangan_id, kod)
);

CREATE TABLE sku_sasaran (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  petunjuk_id INTEGER NOT NULL REFERENCES sku_petunjuk(id) ON DELETE CASCADE,
  user_id TEXT REFERENCES users(id) ON DELETE CASCADE,   -- NULL = sasaran lalai semua pegawai
  tahun INTEGER NOT NULL,
  sasaran INTEGER NOT NULL CHECK (sasaran >= 0),
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
-- NULL tidak unik dalam SQLite: guna '' sebagai kunci lalai (setara nullsNotDistinct).
CREATE UNIQUE INDEX sku_sasaran_unik ON sku_sasaran(petunjuk_id, COALESCE(user_id, ''), tahun);

-- Petunjuk cadangan PRD §4.6 (sasaran tidak diisi — ditetapkan Penyelaras bila SKU rasmi muktamad).
INSERT INTO sku_petunjuk (cawangan_id, kod, nama, formula, jenis_event_id, susunan, aktif, created_at, updated_at) VALUES
  ('cpf-pahang', 'SKU-01', 'Bil. event dikendalikan (sebagai PIC)', 'event_pic', NULL, 1, 1, strftime('%Y-%m-%dT%H:%M:%fZ'), strftime('%Y-%m-%dT%H:%M:%fZ')),
  ('cpf-pahang', 'SKU-02', 'Bil. event disertai', 'event_terlibat', NULL, 2, 1, strftime('%Y-%m-%dT%H:%M:%fZ'), strftime('%Y-%m-%dT%H:%M:%fZ')),
  ('cpf-pahang', 'SKU-03', 'Bil. pameran', 'event_terlibat', (SELECT id FROM jenis_event WHERE nama = 'Pameran'), 3, 1, strftime('%Y-%m-%dT%H:%M:%fZ'), strftime('%Y-%m-%dT%H:%M:%fZ')),
  ('cpf-pahang', 'SKU-04', 'Bil. ceramah', 'event_terlibat', (SELECT id FROM jenis_event WHERE nama = 'Ceramah'), 4, 1, strftime('%Y-%m-%dT%H:%M:%fZ'), strftime('%Y-%m-%dT%H:%M:%fZ')),
  ('cpf-pahang', 'SKU-05', 'Bil. dialog', 'event_terlibat', (SELECT id FROM jenis_event WHERE nama = 'Dialog'), 5, 1, strftime('%Y-%m-%dT%H:%M:%fZ'), strftime('%Y-%m-%dT%H:%M:%fZ')),
  ('cpf-pahang', 'SKU-06', 'Bil. bahan kesedaran dihasilkan', 'bahan_dihasilkan', NULL, 6, 1, strftime('%Y-%m-%dT%H:%M:%fZ'), strftime('%Y-%m-%dT%H:%M:%fZ')),
  ('cpf-pahang', 'SKU-07', 'Bil. peserta dicapai', 'peserta_pic', NULL, 7, 1, strftime('%Y-%m-%dT%H:%M:%fZ'), strftime('%Y-%m-%dT%H:%M:%fZ'));

-- Jana slide: pelayar menjana .pptx dan memuat naik hasilnya; pelayan menyimpan status & fail.
CREATE TABLE slide_tema (
  cawangan_id TEXT PRIMARY KEY,
  warna_utama TEXT NOT NULL DEFAULT '#0D3B36',
  warna_aksen TEXT NOT NULL DEFAULT '#0F7B5A',
  organisasi TEXT NOT NULL DEFAULT 'Cawangan Penguatkuasaan Farmasi Pahang',
  logo_key TEXT,
  logo_saiz INTEGER,
  dikemaskini_oleh TEXT REFERENCES users(id) ON DELETE SET NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE slide_jobs (
  id TEXT PRIMARY KEY,
  cawangan_id TEXT NOT NULL,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  tajuk TEXT NOT NULL,
  parameter TEXT NOT NULL,                              -- JSON
  status TEXT NOT NULL DEFAULT 'diproses' CHECK (status IN ('menunggu','diproses','siap','gagal')),
  ralat TEXT,
  output_key TEXT,
  saiz INTEGER,
  bilangan_slide INTEGER,
  tempoh_ms INTEGER,
  selesai_pada TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX slide_jobs_user ON slide_jobs(user_id, created_at);
