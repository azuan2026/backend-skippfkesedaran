# Production: Cloudflare Containers — `teamedia.pautanfarmasi.my`

## Seni bina

```
Pengguna ──HTTPS──▶ Worker frontend "skippf-kesedaran-prod" (Next.js/OpenNext, custom domain)
                         │  service binding BACKEND (tiada URL awam untuk backend)
                         ▼
                    Worker "skippf-api" ──▶ Durable Object "Backend" (satu: "utama")
                                                 │ ctx.container (standard-1: ½ vCPU, 4 GiB, 8 GB)
                                                 ▼
                                   Container Laravel: FrankenPHP :8000 + 2 queue worker
                                     │ TLS                       │ S3 API
                                     ▼                           ▼
                           Postgres terurus (Neon,      R2: skippf-bahan-prod (fail)
                           Singapura)                       skippf-backup-prod (backup)
```

- **Container tiada keadaan.** DB di Postgres terurus, fail di R2. Cakera container dikosongkan setiap kali ia bermula semula.
- **Mula/tidur:**
  - Container bangun bila ada permintaan. Dari sejuk, ia sedia dalam ±5–15 s: masa mula container, `migrate`, kemudian `optimize`.
  - Ia tidur selepas 20 minit tanpa permintaan.
  - Selagi jadual `jobs` masih ada job (cth. proses video), alarm setiap 10 minit memastikan container tidak ditidurkan.
- **Tugas berjadual:** Cron Trigger `0 0,4,9,19 * * *` (UTC) menggantikan `schedule:work`.

  | MYT | Tugas |
  |-----|-------|
  | 03:00 | `pinjaman:semak-lewat`, `bahan:bersih-draf`, `backup once` (pg_dump → R2 + salinan media) |
  | 08:00 | `pinjaman:semak-lewat`, `notifikasi:harian` |
  | 12:00, 17:00 | `pinjaman:semak-lewat` |

  `pinjaman:semak-lewat` juga dijalankan setiap kali container bermula.

  Jadual `routes/console.php` kekal untuk deployment docker-compose (staging). Jika mengubah jadual, kemas kini kedua-duanya: `cloudflare/src/index.ts` (`jadual()`) dan `triggers.crons`.
- **Imej:** stage `cloudflare` (terakhir) dalam `Dockerfile`, iaitu `prod` + `postgresql-client` 17 + `awscli` + `docker/cloudflare/mula.sh`.

## Anggaran kos (USD/bulan)

- Workers Paid: 5.
- Container standard-1, ±5–6 jam hidup sehari (waktu pejabat + 4 bangun berjadual): ±6–8.
- Neon (pelan percuma, 0.5 GB): 0.
- R2: 0 dalam had percuma (10 GB).

**Jumlah ±USD 11–13 (±RM 50–60).** Untuk jimat, tetapkan `CONTAINER_INSTANCE=basic` (1 GiB). Sesuai jika proses video jarang.

## Had storan 10 GB (had percuma R2, jumlah seluruh akaun)

- `STORAN_KUOTA_GB=9.5`: platform mengira saiz sebenar `skippf-bahan-prod` + `skippf-backup-prod`, campur draf yang sedang dimuat naik.
  - Muat naik yang akan melebihi had ditolak dengan mesej jelas. Ini meliputi bahan, templat, gambar inventori, logo dan output slide.
  - Penggunaan dipaparkan di halaman **Statistik** untuk penyelaras dan superadmin, dengan amaran pada 80% dan 95%.
- `BACKUP_MEDIA=tanpa-video`: backup media tidak menyalin video dan slide, supaya fail besar tak dikira dua kali. Gambar, poster, dokumen dan templat tetap dibackup.
- `BAHAN_HAD_VIDEO_MB=500`: had saiz setiap video. Lalai staging 2048.
- `SLIDE_SIMPAN_HARI=30`: fail slide yang dijana dibuang selepas 30 hari, dan boleh dijana semula.
- Backup DB (pg_dump) disimpan 30 hari (lifecycle). Saiznya kecil (< 1 MB setiap satu pada saiz semasa).
- Bucket staging berada dalam akaun yang sama. Saiznya kini < 1 MB, tetapi pastikan ia kekal kecil.

## Persediaan sekali (go-live)

Tanda ✋ = perlu dibuat oleh pemilik akaun.

1. ✋ **Workers Paid:** Cloudflare dashboard → Workers & Pages → Plans → Workers Paid.
2. ✋ **Postgres terurus (Neon):**
   - Projek baharu, region **AWS Asia Pacific (Singapore)**, Postgres 17.
   - Catat host, database, user dan password. Guna sambungan **direct**, bukan pooler.
3. **Bucket R2:**
   - `wrangler r2 bucket create skippf-bahan-prod --location apac`, dan `skippf-backup-prod` dengan cara yang sama.
   - Lifecycle backup: `wrangler r2 bucket lifecycle add skippf-backup-prod padam-db-lama db/ --expire-days 30`.
4. ✋ **Token API R2:**
   - Dashboard → R2 → Manage API tokens → *Object Read & Write*, terhad kepada 2 bucket di atas.
   - Catat Access Key ID, Secret dan endpoint `https://<akaun>.r2.cloudflarestorage.com`.
5. ✋ **Google OAuth client:** tambah perkara berikut.
   - *Authorized redirect URI*: `https://teamedia.pautanfarmasi.my/api/auth/google/callback`
   - *Authorized JavaScript origin*: `https://teamedia.pautanfarmasi.my`
6. **Secrets backend** (dalam `cloudflare/`):
   - Isi fail `cloudflare/.secrets.production`. Format `NAMA=nilai`; fail ini tidak dijejak git. Senarai nama: `secrets.required` dalam `wrangler.jsonc`.
   - Jalankan `pnpm wrangler secret bulk .secrets.production`, kemudian **padam fail itu**.
   - `APP_KEY` baharu: `docker compose exec app php artisan key:generate --show`.
   - **Simpan APP_KEY & kata laluan DB di pengurus kata laluan:** ia diperlukan untuk pulih.
7. **Deploy backend:**
   - `cd cloudflare && pnpm install && pnpm run deploy` (Docker mesti berjalan; build ±5 min).
   - Deploy pertama mengambil beberapa minit sebelum container tersedia.
8. **Deploy frontend:** `cd ../frontend-skippfkesedaran && pnpm cf:deploy:prod`. Ini memasang custom domain secara automatik (zon `pautanfarmasi.my` dalam akaun yang sama).
9. **CORS bucket fail** (sekali): `cd cloudflare && pnpm wrangler r2 bucket cors set skippf-bahan-prod --file cors-prod.json`. Peraturannya sama dengan `bahan:sedia-bucket`: GET/PUT/HEAD dari domain production sahaja.
10. **Semakan go-live:**
    - `https://teamedia.pautanfarmasi.my` dibuka; log masuk Google → akaun superadmin.
    - Muat naik gambar dan video → thumbnail siap.
    - Jana slide → muat turun.
    - Import inventori (Inventori → Import → `migrasi/inventori-stor-cpf-pahang.csv`).
    - `wrangler tail skippf-api`: tiada ralat. Cetus cron secara manual dari dashboard (Triggers → Cron → *Trigger*) dan semak log `[jadual …]`.
    - Latihan pulih: dari dashboard Containers, atau sementara melalui `exec`. Lihat bahagian Backup di bawah.
11. Senarai semak OWASP "Sebelum go-live" dalam `docs/keselamatan-owasp.md`.

## Operasi

- **Deploy semula backend:**
  - `cd cloudflare && pnpm run deploy`.
  - Container lama menerima SIGTERM. Pekerja queue menghabiskan job semasa, kemudian container keluar dalam masa 15 minit.
  - Migrasi dijalankan semasa container baharu bermula.
- **Log:**
  - `pnpm wrangler tail skippf-api`. Log Laravel ke stderr, tahap `warning`.
  - Dashboard → Workers → skippf-api → Logs (observability).
- **Tukar tetapan bukan rahsia:** ubah `vars` dalam `wrangler.jsonc` → deploy.
- **Tukar rahsia:** `pnpm wrangler secret put NAMA` → deploy. Container hanya membaca env semasa bermula.
- **Emel sebenar:** tukar `MAIL_MAILER` dan tambah secret `MAIL_*`.

## Backup & pulih

- **Backup harian:** 03:00 MYT ke `skippf-backup-prod/db/` (simpan 30 hari) dan `media/`. Neon juga menyimpan sejarah titik-masa sendiri (pelan percuma: 6 jam).
- **Latihan pulih:**
  - Perintah `backup uji-pulih` mencipta DB sementara `<db>_uji_pulih` dalam Neon dan membandingkan kiraan jadual.
  - Jalankan dengan exec melalui Worker, atau dari mesin dengan env production:
    `docker run --rm --env-file prod.env skippf-backend:cloudflare backup uji-pulih`
- **Pulih sebenar:**
  - Pulihkan dump ke Neon dengan `pg_restore --clean --if-exists --no-owner`, sama seperti dalam `docs/backup-pulih.md`. Hos dan port ialah Neon, dan perlu `PGSSLMODE=require`.
  - Atau guna *branch restore* Neon.

## Diuji (10 Dis 2026, setempat)

- `wrangler dev` dengan container tidak disokong di Windows. Imej stage `cloudflare` diuji terus dengan Docker, guna env yang sama seperti yang dihantar Worker:
  - Sedia dalam 4 s (termasuk migrasi DB kosong).
  - `/up` dan `/api/health` OK.
  - FrankenPHP + 2 pekerja queue berjalan.
- Semua arahan berjadual berjaya melalui `exec`. `backup once` → R2 OK. `backup uji-pulih` **LULUS** (36 jadual).
- SIGTERM: keluar dalam 1 s, kod 0.
- Worker (`cloudflare/src/index.ts`) lulus typecheck. Laluan Worker → Durable Object → container diuji semasa deploy pertama.
