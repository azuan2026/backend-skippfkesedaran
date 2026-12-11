-- Fasa D: inventori stor & pinjaman.

CREATE TABLE inventori_item (
  id TEXT PRIMARY KEY,
  cawangan_id TEXT NOT NULL REFERENCES cawangan(id),
  kod TEXT NOT NULL,                                     -- INV-0001
  nama TEXT NOT NULL,
  kategori_inventori_id INTEGER NOT NULL REFERENCES kategori_inventori(id),
  jenis TEXT NOT NULL CHECK (jenis IN ('berunit','pukal')),
  kuantiti INTEGER NOT NULL DEFAULT 0 CHECK (kuantiti >= 0), -- pukal: stok dalam stor
  lokasi_simpanan TEXT,
  nilai TEXT,                                            -- perpuluhan 2 tempat sebagai teks (cth. "1200.50")
  keterangan TEXT,
  gambar_key TEXT,
  thumbnail_key TEXT,
  gambar_saiz INTEGER,                                   -- gambar + thumbnail (kuota storan)
  dicipta_oleh TEXT NOT NULL REFERENCES users(id),
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  deleted_at TEXT,
  UNIQUE (cawangan_id, kod)
);
CREATE INDEX inventori_item_kategori ON inventori_item(cawangan_id, kategori_inventori_id);

CREATE TABLE inventori_unit (
  id TEXT PRIMARY KEY,
  item_id TEXT NOT NULL REFERENCES inventori_item(id) ON DELETE CASCADE,
  kod TEXT NOT NULL,                                     -- INV-0001-01
  status TEXT NOT NULL DEFAULT 'dalam_stor' CHECK (status IN ('dalam_stor','dipinjam','penyelenggaraan','hilang','dilupus')),
  catatan TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  UNIQUE (item_id, kod)
);
CREATE INDEX inventori_unit_kod ON inventori_unit(kod);
CREATE INDEX inventori_unit_status ON inventori_unit(status);

-- Sejarah pergerakan / perubahan (append-only).
CREATE TABLE inventori_pergerakan (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  item_id TEXT NOT NULL REFERENCES inventori_item(id) ON DELETE CASCADE,
  unit_id TEXT REFERENCES inventori_unit(id) ON DELETE SET NULL,
  jenis TEXT NOT NULL,
  kuantiti INTEGER,
  dari TEXT,
  ke TEXT,
  catatan TEXT,
  pinjaman_id TEXT,
  user_id TEXT REFERENCES users(id) ON DELETE SET NULL,
  created_at TEXT NOT NULL
);
CREATE INDEX inventori_pergerakan_item ON inventori_pergerakan(item_id, id);
CREATE INDEX inventori_pergerakan_pinjaman ON inventori_pergerakan(pinjaman_id);
-- Hanya ON DELETE SET NULL (unit_id/user_id → NULL) dibenarkan; perubahan lain ditolak.
CREATE TRIGGER inventori_pergerakan_tiada_ubah BEFORE UPDATE ON inventori_pergerakan
  WHEN NOT (NEW.id IS OLD.id AND NEW.item_id IS OLD.item_id AND NEW.jenis IS OLD.jenis
    AND NEW.kuantiti IS OLD.kuantiti AND NEW.dari IS OLD.dari AND NEW.ke IS OLD.ke
    AND NEW.catatan IS OLD.catatan AND NEW.pinjaman_id IS OLD.pinjaman_id AND NEW.created_at IS OLD.created_at
    AND (NEW.unit_id IS OLD.unit_id OR NEW.unit_id IS NULL) AND (NEW.user_id IS OLD.user_id OR NEW.user_id IS NULL))
BEGIN SELECT RAISE(ABORT, 'Sejarah pergerakan tidak boleh diubah.'); END;

CREATE TABLE pinjaman (
  id TEXT PRIMARY KEY,
  cawangan_id TEXT NOT NULL REFERENCES cawangan(id),
  kod TEXT NOT NULL,                                     -- PJ-2026-0001
  pemohon_id TEXT NOT NULL REFERENCES users(id),
  event_id TEXT REFERENCES events(id) ON DELETE SET NULL,
  tujuan TEXT,
  tarikh_ambil TEXT NOT NULL,                            -- YYYY-MM-DD
  tarikh_pulang TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'dimohon'
    CHECK (status IN ('dimohon','diluluskan','ditolak','dikeluarkan','lewat','dipulangkan','dibatalkan')),
  sebab TEXT,
  catatan TEXT,
  disemak_oleh TEXT REFERENCES users(id),
  disemak_pada TEXT,
  dikeluarkan_oleh TEXT REFERENCES users(id),
  dikeluarkan_pada TEXT,
  dipulangkan_pada TEXT,
  lewat_pada TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  UNIQUE (cawangan_id, kod)
);
CREATE INDEX pinjaman_status_ambil ON pinjaman(cawangan_id, status, tarikh_ambil);
CREATE INDEX pinjaman_pemohon ON pinjaman(pemohon_id, status);
CREATE INDEX pinjaman_event ON pinjaman(event_id);

CREATE TABLE pinjaman_item (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  pinjaman_id TEXT NOT NULL REFERENCES pinjaman(id) ON DELETE CASCADE,
  item_id TEXT NOT NULL REFERENCES inventori_item(id),
  kuantiti INTEGER NOT NULL,
  kuantiti_keluar INTEGER NOT NULL DEFAULT 0,            -- pukal sahaja
  kuantiti_pulang INTEGER NOT NULL DEFAULT 0,
  selesai INTEGER NOT NULL DEFAULT 0,                    -- pukal: pemulangan sudah direkod
  catatan_pulang TEXT,
  UNIQUE (pinjaman_id, item_id)
);
CREATE INDEX pinjaman_item_item ON pinjaman_item(item_id);

CREATE TABLE pinjaman_unit (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  pinjaman_item_id INTEGER NOT NULL REFERENCES pinjaman_item(id) ON DELETE CASCADE,
  unit_id TEXT NOT NULL REFERENCES inventori_unit(id),
  keluar_pada TEXT NOT NULL,
  pulang_pada TEXT,
  keadaan_pulang TEXT CHECK (keadaan_pulang IN ('baik','rosak','hilang')),
  catatan TEXT,
  dipulangkan_kepada TEXT REFERENCES users(id)
);
CREATE INDEX pinjaman_unit_unit ON pinjaman_unit(unit_id, pulang_pada);
CREATE INDEX pinjaman_unit_baris ON pinjaman_unit(pinjaman_item_id);

-- Pengawal dalam db.batch() (satu transaksi): `INSERT INTO penjaga (v) VALUES ((SELECT count(*) ... syarat))`.
-- Jika keadaan sudah berubah oleh permintaan serentak, kiraan 0 → CHECK gagal → seluruh batch dibatalkan.
-- Baris dibuang pada hujung batch yang sama.
CREATE TABLE penjaga (v INTEGER NOT NULL CHECK (v > 0));

-- Kunci optimistik (setara pg_advisory_xact_lock): kelulusan pinjaman menaikkan `n` bagi `tempah:<cawangan>`
-- dalam batch yang sama dengan pengawal `n = nilai dibaca + 1`; dua kelulusan serentak → satu gagal (409).
CREATE TABLE versi (kunci TEXT PRIMARY KEY, n INTEGER NOT NULL DEFAULT 0);
