# Pelan: backend ke Cloudflare Workers + D1 + R2 (percuma)

Keputusan Hafiz (11 Dis 2026): production 100% Cloudflare, tanpa bayaran, tanpa hos luar.
Backend Laravel ditulis semula sebagai Worker TypeScript (`workers-api/`, Hono + D1 + R2).
Laravel kekal sebagai rujukan (staging di PC) sehingga Worker lulus semua ujian & E2E yang sama.

## Seni bina

```
Pelayar ──HTTPS──▶ Worker frontend (Next.js/OpenNext, teamedia.pautanfarmasi.my)
                       │ /api/* — service binding BACKEND (tiada URL awam untuk API)
                       ▼
                  Worker "skippf-api" (Hono) ──▶ D1 "skippf-prod"   (data)
                                              └─▶ R2 skippf-bahan-prod (fail, melalui binding)
                  Cron Trigger ─▶ tugas berjadual (pinjaman lewat, notifikasi, pembersihan, backup)
```

**Prinsip:** kontrak API (laluan, kod status, bentuk JSON, mesej BM) sama dengan Laravel, supaya
frontend dan ujian E2E sedia ada membuktikan kesetaraan. Ujian Pest dipindahkan ke Vitest (runtime workerd sebenar).

## Had pelan percuma & cara patuh

| Had | Nilai | Kesan / penyelesaian |
|---|---|---|
| CPU setiap permintaan | 10 ms | Kerja berat dipindah ke **pelayar**: thumbnail & pratonton video (canvas), jana slide `.pptx`, ZIP bahan, label QR. Eksport Excel kekal di Worker (fail kecil, ZIP tanpa mampatan). Worker hanya simpan/semak data. |
| Permintaan | 100k/hari | Jauh melebihi keperluan cawangan (panggilan service binding tidak dikira berasingan). |
| Badan permintaan | 100 MB | Muat naik besar dipecah (multipart R2, setiap bahagian < 100 MB) dan distrim melalui Worker ke binding R2 — **tiada token API R2 / CORS diperlukan**. |
| D1 | 500 MB/DB, 5 juta baca & 100k tulis/hari | Saiz DB kini < 1 MB. Indeks pada semua carian; `last_activity` sesi dikemas kini paling kerap 5 minit. |
| Backup D1 | Time Travel 7 hari | + eksport harian jadual ke R2 (cron) untuk simpanan 30 hari. |
| R2 | 10 GB | Kuota 9.5 GB sedia ada dikekalkan (`/api/storan`). |
| Cron | 5/akaun | Satu cron berbilang jadual (seperti rancangan Containers). |
| E-mel keluar | Tiada (Free) | Notifikasi dalam aplikasi sahaja (sama seperti sekarang, `MAIL_MAILER=log`). |

## Fasa penulisan semula (gate kelulusan Hafiz setiap fasa)

| Fasa | Skop | Bukti |
|---|---|---|
| **A** ✅ | Asas Worker, skema D1, log masuk Google + dev, sesi & CSRF, `/me`, pengguna (admin), audit log, data rujukan, direktori pegawai | 71 ujian Vitest (port AuthTest, AdminUserTest, AuditLogTest, ReferenceTest, EmailDomainTest + sesi/CSRF) · ujian asap `wrangler dev` |
| **B** ✅ | Event (CRUD, kelulusan, pertindihan, laporan, batal), dashboard, notifikasi | 91 ujian Vitest (+ EventTest, DashboardTest, NotifikasiTest bahagian event) · **E2E `fasa0` + `fasa1-event` + `fasa1-dashboard`: 14/14 lulus** (Next.js → Worker setempat) |
| **C** ✅ | Bahan: muat naik multipart melalui Worker → R2, kelulusan, muat turun (sokong Range untuk video), kuota storan, thumbnail di pelayar, ZIP di pelayar | 105 ujian Vitest (+ BahanTest) · **E2E `fasa0` + `fasa1-*`: 18/18 lulus** (`fasa1-video-besar` 1 GB opt-in; video H.264 sebenar 20 MB diuji manual: poster 1280×720 + durasi + Range 206) |
| **D** ✅ | Inventori, unit, stok, import CSV, label (pelayar), pinjaman & ketersediaan, semak lewat | 129 ujian Vitest (+ InventoriTest, PinjamanTest, NotifikasiTest bahagian pinjaman, + ujian konflik serentak & import 1000 baris) · **E2E `fasa2-inventori` + `fasa2-pinjaman`: 5/5 lulus**; regresi `fasa0` + `fasa1-*`: 18/18 |
| **E** ✅ | Templat & versi, SKU, statistik, eksport Excel, slide `.pptx` (pelayar) | 145 ujian Vitest (+ TemplatTest, SkuTest, StatistikTest, SlideTest bahagian pelayan) · **E2E regresi penuh 29 lulus / 1 skip** (video 1 GB opt-in) |
| **F** ⏳ | Cron (semua tugas berjadual), backup D1 → R2 + latihan pulih, deploy staging & production, semakan go-live | Cron & backup: **150 ujian Vitest** (+ BackupTest: latihan pulih automatik) · latihan pulih setempat lulus (`docs/backup-pulih-workers.md`) · deploy: **tertunda — akaun capai had 10 DB D1** |

Perubahan frontend yang dijangka (fasa C/E): proxy `/api/*` menstrim badan permintaan (tidak dibuffer);
penjanaan slide/Excel/ZIP/thumbnail berpindah ke komponen pelayar. Selebihnya tidak berubah.

## Pembangunan setempat

```bash
cd workers-api
pnpm install
cp .dev.vars.example .dev.vars          # DEV_LOGIN=true, FRONTEND_URL=http://localhost:3000
pnpm db:migrate:local && pnpm db:seed-dev:local
pnpm dev                                # http://127.0.0.1:8787
pnpm test                               # Vitest dalam runtime workerd (DB bersih setiap ujian)
# Frontend: BACKEND_URL=http://127.0.0.1:8787 pnpm dev
```

## Keputusan reka bentuk Fasa A

- **Sesi:** token rawak 256-bit dalam cookie `skippf_sesi` (HttpOnly, SameSite=Lax, Secure di production);
  D1 hanya menyimpan SHA-256 token. Tamat selepas 480 minit tidak aktif. Login menjana token baharu dan
  membuang sesi lama (elak session fixation). Nyahaktif pengguna memadam semua sesinya.
- **CSRF:** permintaan mengubah data diterima jika `Sec-Fetch-Site: same-origin`, atau `X-XSRF-TOKEN`
  sepadan cookie `XSRF-TOKEN` (sama seperti Laravel). Ralat 419.
- **OAuth Google:** aliran authorization code dengan `state` dalam cookie HttpOnly 10 minit; `id_token`
  diterima terus dari endpoint token Google (TLS) dan `aud`/`iss`/`exp` disemak. Semakan domain & claim `hd`
  sama seperti Laravel.
- **Audit log:** append-only dikuatkuasakan oleh trigger SQLite (UPDATE/DELETE ditolak).
- **ID:** pengguna guna ULID (serasi data Laravel); jadual rujukan guna integer autoincrement.

## Keputusan reka bentuk Fasa B

- **Masa:** disimpan sebagai ISO-8601 UTC (`toISOString`) supaya perbandingan rentetan = perbandingan masa;
  API memulangkan format Laravel `2027-01-15T01:00:00+00:00`. Teks BM (julat, pagi/petang/malam) dikira
  dalam waktu Malaysia (UTC+8 tetap). Ujian guna `tetapMasa()` (setara `Carbon::setTestNow`).
- **ID:** ULID huruf kecil, sama seperti `Str::ulid()` (frontend/E2E bergantung pada format ini).
- **Notifikasi:** pelan percuma tiada e-mel keluar, jadi mesej disimpan dalam peti keluar `notifikasi_keluar`
  (setara pemacu `log` Laravel sekarang). `notifikasi_log` mengelak peringatan berjadual dihantar dua kali.
  Penghantaran sebenar (e-mel / dalam aplikasi) diputuskan kemudian.
- **Cron:** satu Cron Trigger `0 * * * *`; tugas dipilih ikut jam MYT — 08:00 notifikasi harian
  (peringatan event H-3/H-1, laporan tertunggak setiap 7 hari), 03:00 buang sesi tamat. Fasa D/F menambah
  semak pinjaman lewat, bersih draf dan backup ke handler yang sama.
- **Jadual `bahan`** sudah dicipta (dashboard memerlukannya); endpoint bahan dalam Fasa C. `thumbnailUrl`
  akan menjadi `/api/bahan/{id}/thumbnail` (same-origin, distrim dari R2).

## Keputusan reka bentuk Fasa C

- **Muat naik:** `/upload/url` memulangkan URL same-origin `/api/bahan/{id}/upload/bahagian?partNumber=N`;
  enjin upload frontend tidak berubah (multipart 16 MB, 3 serentak, sambung semula). Worker menstrim badan ke
  binding R2 (`put` / `uploadPart`) melalui `FixedLengthStream` (saiz bahagian disemak). Binding R2 tiada
  `listParts`, jadi bahagian diterima direkod dalam `bahan_bahagian` (D1). Tiada token API R2 / CORS / URL presigned.
- **Semak kandungan:** bait pertama fail disemak (magic bytes) semasa `selesai`; fail menyamar dibuang (422).
- **Thumbnail:** dijana pelayar pemuat naik (canvas: gambar dengan orientasi EXIF; bingkai video + durasi), dihantar
  ke `/upload/thumbnail` sebelum `selesai`. `media.status` = `siap` / `gagal` (pelayar tak dapat nyahkod, cth. HEIC
  di Chrome) / `tiada` (PDF). Preview video 720p (transkod) digugurkan — video asal distrim dengan Range.
- **Hidangan fail:** `/fail` (inline, Range, ETag/304), `/thumbnail`, `/muat-turun` (attachment, audit) — semua
  melalui sesi; `nosniff`; MIME daripada senarai dibenarkan sahaja.
- **ZIP:** `GET /api/events/{id}/bahan-zip` memulangkan senarai fail (audit `bahan.zip`); ZIP dibina dalam pelayar
  (`client-zip`, STORE) — Worker percuma tidak boleh mengira CRC untuk fail besar dalam had CPU 10 ms.
- **Kuota:** dikira dari D1 (`SUM(saiz + thumbnail_saiz)` bahan bukan draf, termasuk dipadam lembut; draf = tempahan),
  `STORAN_KUOTA_GB` (production 9.5). Backup (Fasa F) & fail fasa lain akan ditambah pada pengiraan yang sama.
- **Cron 03:00 MYT:** draf > 72 jam dibuang (multipart dibatalkan, objek dipadam).
- **Proxy frontend** kini menstrim badan permintaan (`duplex: "half"`), dan membuang header `expect`.

## Keputusan reka bentuk Fasa D

- **Kod dijana dalam SQL:** `INV-####`, `INV-####-NN` dan `PJ-YYYY-####` dikira dalam `INSERT ... SELECT MAX(...)+1`
  dalam batch yang sama (D1 menjalankan batch secara bersiri) — setara `pg_advisory_xact_lock`, tanpa jadual kunci.
- **Pengawal batch (`penjaga`):** setara `lockForUpdate`. Pernyataan pertama batch menyemak keadaan masih sama
  (status pinjaman, unit masih `dalam_stor`, stok tidak berubah); jika tidak, CHECK gagal → seluruh batch dibatalkan → 409
  "Data telah berubah". Stok pukal juga dilindungi `CHECK (kuantiti >= 0)`.
- **Kelulusan pinjaman:** kunci optimistik `versi('tempah:<cawangan>')` — dua kelulusan serentak untuk unit terakhir:
  satu berjaya, satu 409 (diuji).
- **Import pukal:** item, unit (CTE rekursif) dan sejarah dimasukkan dengan 3 pernyataan berasaskan `json_each` —
  1000 baris dalam satu permintaan tanpa melepasi had CPU 10 ms / had 100 parameter D1. Had tambahan:
  **2000 unit setiap import** (had 100k tulisan D1 sehari pada pelan percuma).
- **Gambar item:** pelayar mengecilkan (1600 px) + menjana thumbnail (480 px); Worker menyemak magic bytes
  (JPG/PNG/WEBP, ≤ 10 MB), simpan ke R2 `inventori/<item>/`, hidang melalui `/api/inventori/{id}/gambar|thumbnail?v=…`.
  Saiz dikira dalam kuota storan (`gambar_saiz`).
- **Label QR:** endpoint memulangkan data; QR dijana pelayar (tiada perubahan frontend).
- **Sejarah pergerakan append-only:** pencetus menolak UPDATE (kecuali `ON DELETE SET NULL`).
- **Cron setiap jam:** `pinjaman:semak-lewat` (Dikeluarkan + lepas tarikh pulang → Lewat, audit) diikuti notifikasi
  `PinjamanLewat` kepada pemohon & Pengurus Stor aktif (ulang setiap 3 hari, tiada pendua). 08:00 MYT turut menjalankannya
  dalam `notifikasiHarian`.


## Keputusan reka bentuk Fasa E

- **Templat:** fail dihantar sebagai **badan mentah** (`POST /api/templat?tajuk=…&namaFail=…`, `POST /:id/versi?catatan=…`)
  dan distrim terus ke R2 (`FixedLengthStream`) — tiada parsing multipart 25 MB (had CPU). Kandungan sebenar disemak
  selepas simpan melalui bacaan julat 512 bait (ZIP/OLE/PDF/teks ikut sambungan); fail menyamar (cth. `.exe` → `.docx`)
  dibuang serta-merta. `muat-turun` memulangkan `{url, namaFail}` seperti dahulu, `url` kini `/api/templat/{id}/fail?versi=n`.
  Versi baharu dilindungi pengawal `penjaga` (dua muat naik serentak → 409, objek R2 dibuang).
- **SKU:** kiraan ikut bulan MYT dengan `strftime('%m', mula, '+8 hours')`; satu pernyataan per petunjuk dalam satu batch.
  Sasaran disimpan set-based (`json_each`: DELETE + INSERT dalam satu transaksi); indeks unik `COALESCE(user_id,'')`
  menggantikan `nullsNotDistinct`. Petunjuk cadangan SKU-01…07 diisi oleh migrasi 0007; **sasaran tidak diisi**
  (menunggu SKU rasmi).
- **Statistik & eksport Excel:** satu batch 7 pertanyaan. `.xlsx` dijana di Worker oleh `lib/xlsx.ts` (ZIP *stored*,
  sel teks `inlineStr` — rentetan `=…` tidak pernah jadi formula). Fail kecil → kos CPU minimum; kontrak & nama fail sama.
- **Slide:** `POST /api/slide` mencipta job `diproses`; pelayar memuat `GET /:id/data` (event, media terpilih, tema,
  had), menjana `.pptx` dengan **pptxgenjs** (port terus PenjanaSlide: kolaj tajuk, carta bar native, jadual senarai,
  slide event + galeri, video dibenam ≤ 50 MB dengan poster, penutup) dan memuat naik ke `PUT /:id/fail`
  (badan mentah ≤ 95 MB, disemak tandatangan ZIP). Video dibenam dihadkan bajet 70 MB supaya muat had 100 MB Workers;
  selebihnya poster + pautan. Ralat pelayar → `POST /:id/gagal`. Job `diproses` > 30 minit (tab ditutup) ditanda gagal
  semasa senarai/cipta seterusnya. Fail slide dibuang selepas 30 hari (cron 03:00). Saiz slide, templat & logo dikira
  dalam kuota storan.


## Keputusan reka bentuk Fasa F

- **Cron (setara Laravel `routes/console.php`):** setiap jam `pinjaman:semak-lewat`; 02:00 MYT `backup:d1`; 03:00
  buang sesi tamat, `bahan:bersih-draf`, `slide:bersih`, `backup:bersih` (> 30 hari); 08:00 `notifikasi:harian`.
  Satu Cron Trigger `0 * * * *` (had 5 cron seakaun).
- **Backup D1 → R2:** bucket berasingan `skippf-backup-{staging,prod}` (binding `BACKUP`, lifecycle 30 hari sedia ada).
  JSON dijana oleh D1 (`json_group_array(json_array(...))`) dalam pusingan `batch` 500 baris/jadual — Worker hanya
  menyalur rentetan (CPU 10 ms). Had rowid ditetapkan pada pusingan pertama (syot konsisten untuk jadual kecil).
  `manifest.json` ditulis terakhir; backup gagal membuang objek separa. Status & saiz dalam `backup_log`
  (saiz dikira dalam kuota storan). Backup manual: `POST /api/admin/backup` (superadmin, diaudit).
- **Pulih:** `src/lib/pulih.ts` (tiada import — dikongsi ujian & `scripts/pulih-d1.ts` yang dijalankan terus oleh Node)
  menjana `CREATE TABLE` asal → `INSERT` ≤ 90 KB → indeks & pencetus. Sentiasa ke DB baharu. Time Travel (7 hari) pilihan pertama.
