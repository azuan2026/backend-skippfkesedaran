-- Fasa C: bahagian multipart yang telah diterima (binding R2 tiada listParts), saiz thumbnail untuk kuota.
CREATE TABLE bahan_bahagian (
  bahan_id TEXT NOT NULL REFERENCES bahan(id) ON DELETE CASCADE,
  bahagian INTEGER NOT NULL,
  etag TEXT NOT NULL,
  saiz INTEGER NOT NULL,
  PRIMARY KEY (bahan_id, bahagian)
);
ALTER TABLE bahan ADD COLUMN thumbnail_saiz INTEGER;
CREATE INDEX bahan_status_created ON bahan(status, created_at);
