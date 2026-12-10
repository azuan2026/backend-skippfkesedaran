-- Data asas (selamat dijalankan sekali melalui migrasi).
INSERT OR IGNORE INTO cawangan (id, nama, negeri) VALUES ('cpf-pahang', 'Cawangan Penguatkuasaan Farmasi Pahang', 'Pahang');

INSERT INTO daerah (nama) VALUES ('Bentong'),('Bera'),('Cameron Highlands'),('Jerantut'),('Kuantan'),('Lipis'),
  ('Maran'),('Pekan'),('Raub'),('Rompin'),('Temerloh');
INSERT INTO jenis_event (nama) VALUES ('Pameran'),('Ceramah'),('Dialog'),('Lain-lain');
INSERT INTO kategori_bahan (nama) VALUES ('Ubat Tidak Berdaftar'),('Iklan Ubat'),('Kosmetik'),
  ('Penggunaan Ubat Secara Berhemat'),('Am');
INSERT INTO kategori_inventori (nama) VALUES ('Banner / Bunting'),('Rak & Perabot'),('Elektronik (TV/Skrin)'),
  ('Khemah'),('Risalah & Cetakan'),('Lain-lain');
