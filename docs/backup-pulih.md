# Backup & pulih

## Apa yang dibackup

| Data | Cara | Lokasi | Simpanan |
|------|------|--------|----------|
| Database PostgreSQL | `pg_dump -Fc` setiap 24 jam (dan semasa servis `backup` bermula) | volume `backups` (setempat) + R2 `BACKUP_BUCKET/db/` | 7 hari setempat, 30 hari R2 (lifecycle) |
| Fail media (bahan, templat, logo, slide) | `aws s3 sync` bucket bahan → `BACKUP_BUCKET/media/` selepas setiap dump | R2 | Tokokan, tiada padam (fail yang dipadam dalam aplikasi kekal) |

Kunci R2 (`AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`) perlu kebenaran *Object Read & Write* pada kedua-dua bucket.

## Latihan pulih (jalankan setiap bulan / sebelum go-live)

```bash
C="docker compose -p skippf-staging -f docker-compose.staging.yml --env-file .env.staging"
$C exec backup backup uji-pulih
```

Skrip ini: backup sekarang → muat turun dump **terkini dari R2** → pulih ke DB sementara `<db>_uji_pulih`
→ banding kiraan baris setiap jadual dengan DB semasa → padam DB sementara → semak bilangan objek backup media.
Tidak menyentuh DB sebenar. Keluaran `LULUS` / `GAGAL`.

### Rekod latihan

| Tarikh | Persekitaran | Sumber | Keputusan | Masa |
|--------|--------------|--------|-----------|------|
| 9 Dis 2026 | staging | R2 `db/skippf-20261209T081848Z.dump` | LULUS: 36 jadual, 1,147 baris sepadan | 14 s |
| 9 Dis 2026 | staging | R2 `media/` | LULUS: objek ujian dipulih dari backup, SHA-256 sepadan | < 5 s |

## Pulih sebenar (bencana)

> Hentikan aplikasi dahulu supaya tiada tulisan baharu semasa pulih.

```bash
C="docker compose -p skippf-staging -f docker-compose.staging.yml --env-file .env.staging"
$C stop app worker worker-media scheduler

# 1. Pilih dump (setempat: ls /backups, atau R2: aws s3 ls s3://$BACKUP_BUCKET/db/)
$C exec backup sh -c 'aws s3 cp s3://$BACKUP_BUCKET/db/<fail>.dump /tmp/pulih.dump --endpoint-url $AWS_ENDPOINT --region auto'

# 2. Pulih DB (menggantikan data semasa)
$C exec backup sh -c 'pg_restore --clean --if-exists --no-owner -h db -U "$DB_USERNAME" -d "$DB_DATABASE" /tmp/pulih.dump'

# 3. Pulih fail media yang hilang (tokokan; tidak menindih fail sedia ada yang sama)
$C exec backup sh -c 'aws s3 sync s3://$BACKUP_BUCKET/media/ s3://$AWS_BUCKET --endpoint-url $AWS_ENDPOINT --region auto'

$C start app worker worker-media scheduler
curl -fsS http://127.0.0.1:8100/api/health
```

Jika PC/server hilang sepenuhnya: sediakan semula `.env.staging` (simpan salinan di tempat selamat di luar PC,
cth. pengurus kata laluan), `docker compose ... up -d --build`, kemudian langkah 1–3 di atas.
`APP_KEY` mesti sama dengan yang asal supaya sesi/data tersulit boleh dibaca.

## Anggaran RPO / RTO

- **RPO** (kehilangan data maksimum): 24 jam (selang backup). Boleh dikurangkan dengan `BACKUP_INTERVAL_SECONDS`.
- **RTO** (masa pulih): ~15 minit untuk DB saiz semasa (pulih 14 s) + masa bina semula container jika server baharu.
