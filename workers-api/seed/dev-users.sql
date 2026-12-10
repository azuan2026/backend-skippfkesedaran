-- Pengguna dev untuk E2E (setempat sahaja; JANGAN jalankan pada production).
INSERT OR IGNORE INTO users (id, name, email, status, cawangan_id, email_verified_at) VALUES
  ('01JDEV0000000000000000SUPR', 'Superadmin Dev', 'superadmin.dev@moh.gov.my', 'aktif', 'cpf-pahang', strftime('%Y-%m-%dT%H:%M:%fZ','now')),
  ('01JDEV0000000000000000PNYL', 'Penyelaras Dev', 'penyelaras.dev@moh.gov.my', 'aktif', 'cpf-pahang', strftime('%Y-%m-%dT%H:%M:%fZ','now')),
  ('01JDEV0000000000000000STOR', 'Pengurus Stor Dev', 'stor.dev@moh.gov.my', 'aktif', 'cpf-pahang', strftime('%Y-%m-%dT%H:%M:%fZ','now')),
  ('01JDEV0000000000000000PGWI', 'Pegawai Dev', 'pegawai.dev@moh.gov.my', 'aktif', 'cpf-pahang', strftime('%Y-%m-%dT%H:%M:%fZ','now'));
INSERT OR IGNORE INTO user_roles (user_id, role) VALUES
  ('01JDEV0000000000000000SUPR','superadmin'),('01JDEV0000000000000000SUPR','pegawai'),
  ('01JDEV0000000000000000PNYL','penyelaras'),('01JDEV0000000000000000PNYL','pegawai'),
  ('01JDEV0000000000000000STOR','pengurus_stor'),('01JDEV0000000000000000STOR','pegawai'),
  ('01JDEV0000000000000000PGWI','pegawai');
