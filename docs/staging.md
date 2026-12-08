# Staging (Pelan A: Cloudflare percuma + backend di PC)

```
Pelayar ──HTTPS──► Cloudflare Worker "skippf-kesedaran" (frontend Next.js, OpenNext)
                        │ /api/*  (binding Workers VPC "BACKEND")
                        ▼
                 Cloudflare Tunnel "skippf-backend-staging"
                        │ (cloudflared di PC, sambungan keluar sahaja)
                        ▼
                 127.0.0.1:8100  backend Laravel (image produksi, Docker) ──► PostgreSQL (container "db")
                                                             └─ backup harian ──► R2
```

- URL: https://skippf-kesedaran.misi-tobats.workers.dev
- Backend **tidak** terdedah ke internet. Hanya Worker frontend boleh sampai ke backend, melalui binding VPC.
- Staging hanya hidup bila PC hidup dan `scripts/staging-up.sh` berjalan.

| Sumber Cloudflare | ID |
|---|---|
| Worker | `skippf-kesedaran` |
| Tunnel | `skippf-backend-staging` (`40ae2a61-be99-4f37-b186-e68be02bb3f8`) |
| VPC service | `skippf-backend-staging` (`01a250cc-22bc-76f3-99c5-9a6f7403f1ee`) → `127.0.0.1:8100` |
| R2 bucket | `skippf-bahan-staging` (APAC, private, CORS: origin staging + localhost:3000, GET/PUT/HEAD) |
| R2 bucket | `skippf-backup-staging` (APAC, private, objek `db/` dipadam automatik selepas 30 hari) |

## Hidupkan

```bash
cp .env.staging.example .env.staging   # sekali sahaja, kemudian isi nilai
./scripts/staging-up.sh
```

## Isi `.env.staging`

1. `APP_KEY`: `docker run --rm skippf-backend:staging php artisan key:generate --show`
2. `DB_PASSWORD`: jana sekali, cth. `openssl rand -hex 24`. Jangan tukar selepas DB dicipta.
3. **Google OAuth** (Google Cloud Console → APIs & Services → Credentials → *OAuth client ID* → *Web application*):
   - Authorized JavaScript origin: `https://skippf-kesedaran.misi-tobats.workers.dev`
   - Authorized redirect URI: `https://skippf-kesedaran.misi-tobats.workers.dev/api/auth/google/callback`
   - OAuth consent screen: *External*, tambah pengguna ujian (emel pegawai) semasa status *Testing*.
   - Salin Client ID & Secret ke `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET`.
4. **R2** (fail bahan, Fasa 1): dashboard Cloudflare → R2 → *Manage API tokens* → *Create API token*,
   kebenaran *Object Read & Write* untuk bucket `skippf-bahan-staging` dan `skippf-backup-staging`. Salin Access Key ID & Secret ke
   `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY`.
5. `SUPERADMIN_EMAILS`: emel anda (automatik jadi superadmin aktif semasa login pertama).

Selepas tukar `.env.staging`, jalankan semula `./scripts/staging-up.sh`.

**Fail bahan:** pelayar upload/muat turun terus ke R2 melalui presigned URL. CORS bucket mesti benarkan origin staging
(GET/PUT/HEAD). Selepas token R2 diisi, boleh juga jalankan:
`docker compose -p skippf-staging -f docker-compose.staging.yml --env-file .env.staging exec app php artisan bahan:sedia-bucket --origin=https://skippf-kesedaran.misi-tobats.workers.dev --origin=http://localhost:3000`
(token perlu kebenaran *Admin Read & Write* untuk ubah CORS; jika tidak, CORS sedia ada di dashboard sudah mencukupi).
Servis `worker-media` menjana thumbnail & preview video (FFmpeg) dalam PC.

## Database & backup

- PostgreSQL 17 dalam container `db` (volume Docker `skippf-staging_pgdata`). Tiada port didedahkan.
- Servis `backup`: `pg_dump` sekali semasa mula, kemudian setiap 24 jam → volume `skippf-staging_backups`
  (simpan 7 hari) + R2 `skippf-backup-staging/db/` (simpan 30 hari). Tanpa kunci R2, backup disimpan setempat sahaja.
- Kekal dalam had percuma R2 (10 GB): dump DB kini ~36 KB.

```bash
C="docker compose -p skippf-staging -f docker-compose.staging.yml --env-file .env.staging"
$C logs backup                      # status backup
$C exec backup backup once          # backup sekarang
$C exec backup ls -la /backups      # senarai backup setempat
# Pulih (HATI-HATI: menggantikan data semasa)
$C exec backup sh -c 'pg_restore --clean --if-exists -h db -U "$DB_USERNAME" -d "$DB_DATABASE" /backups/<fail>.dump'
```

Pilihan DB untuk pilot (Neon / PlanetScale melalui Cloudflare / server JKNP) diputuskan semasa pindah ke Pelan B:
`pg_dump` dari sini, `pg_restore` ke sana.

## Kemas kini frontend

Dari repo frontend: `pnpm cf:deploy` (build dalam Docker, kemudian deploy ke Workers).

## Pindah ke Pelan B (Workers Paid / Cloudflare Containers)

Image backend yang sama (`--target prod`) boleh dijalankan sebagai Cloudflare Container. Hanya binding `BACKEND`
pada Worker frontend dan tetapan DB perlu ditukar. Tiada perubahan kod aplikasi.
