# Staging (Pelan A: Cloudflare percuma + backend di PC)

```
Pelayar ──HTTPS──► Cloudflare Worker "skippf-kesedaran" (frontend Next.js, OpenNext)
                        │ /api/*  (binding Workers VPC "BACKEND")
                        ▼
                 Cloudflare Tunnel "skippf-backend-staging"
                        │ (cloudflared di PC, sambungan keluar sahaja)
                        ▼
                 127.0.0.1:8100  backend Laravel (image produksi, Docker) ──► PostgreSQL (Neon)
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

## Hidupkan

```bash
cp .env.staging.example .env.staging   # sekali sahaja, kemudian isi nilai
./scripts/staging-up.sh
```

## Isi `.env.staging`

1. `APP_KEY`: `docker run --rm skippf-backend:staging php artisan key:generate --show`
2. **Neon**: dashboard Neon → projek (region Singapura) → *Connect* → salin connection string ke `DB_URL`.
3. **Google OAuth** (Google Cloud Console → APIs & Services → Credentials → *OAuth client ID* → *Web application*):
   - Authorized JavaScript origin: `https://skippf-kesedaran.misi-tobats.workers.dev`
   - Authorized redirect URI: `https://skippf-kesedaran.misi-tobats.workers.dev/api/auth/google/callback`
   - OAuth consent screen: *External*, tambah pengguna ujian (emel pegawai) semasa status *Testing*.
   - Salin Client ID & Secret ke `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET`.
4. **R2** (fail bahan, Fasa 1): dashboard Cloudflare → R2 → *Manage API tokens* → *Create API token*,
   kebenaran *Object Read & Write* untuk bucket `skippf-bahan-staging` sahaja. Salin Access Key ID & Secret ke
   `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY`.
5. `SUPERADMIN_EMAILS`: emel anda (automatik jadi superadmin aktif semasa login pertama).

Selepas tukar `.env.staging`, jalankan semula `./scripts/staging-up.sh`.

## Kemas kini frontend

Dari repo frontend: `pnpm cf:deploy` (build dalam Docker, kemudian deploy ke Workers).

## Pindah ke Pelan B (Workers Paid / Cloudflare Containers)

Image backend yang sama (`--target prod`) boleh dijalankan sebagai Cloudflare Container. Hanya binding `BACKEND`
pada Worker frontend perlu ditukar. Tiada perubahan kod aplikasi.
