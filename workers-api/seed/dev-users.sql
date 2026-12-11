-- Pengguna dev untuk E2E (setempat sahaja; JANGAN jalankan pada production).
INSERT OR IGNORE INTO users (id, name, email, status, cawangan_id, email_verified_at) VALUES
  ('01jdev0000000000000000supr', 'Superadmin Dev', 'superadmin.dev@moh.gov.my', 'aktif', 'cpf-pahang', strftime('%Y-%m-%dT%H:%M:%fZ','now')),
  ('01jdev0000000000000000pnyl', 'Penyelaras Dev', 'penyelaras.dev@moh.gov.my', 'aktif', 'cpf-pahang', strftime('%Y-%m-%dT%H:%M:%fZ','now')),
  ('01jdev0000000000000000stor', 'Pengurus Stor Dev', 'stor.dev@moh.gov.my', 'aktif', 'cpf-pahang', strftime('%Y-%m-%dT%H:%M:%fZ','now')),
  ('01jdev0000000000000000pgwi', 'Pegawai Dev', 'pegawai.dev@moh.gov.my', 'aktif', 'cpf-pahang', strftime('%Y-%m-%dT%H:%M:%fZ','now'));
INSERT OR IGNORE INTO user_roles (user_id, role) VALUES
  ('01jdev0000000000000000supr','superadmin'),('01jdev0000000000000000supr','pegawai'),
  ('01jdev0000000000000000pnyl','penyelaras'),('01jdev0000000000000000pnyl','pegawai'),
  ('01jdev0000000000000000stor','pengurus_stor'),('01jdev0000000000000000stor','pegawai'),
  ('01jdev0000000000000000pgwi','pegawai');
