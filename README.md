# Backend — Platform Bahan Kesedaran CPF Pahang

API Laravel (PHP 8.4) untuk Platform Bahan Kesedaran. Frontend Next.js berada di repo
[`frontend-skippfkesedaran`](https://github.com/azuan2026/frontend-skippfkesedaran) dan mem-proxy semua
`/api/*` ke backend ini, jadi pelayar tak pernah akses backend secara terus.

Status: **Fasa 1 (MVP) sedang dibina**. `v0.1` = Fasa 0. Rujuk PRD §10 untuk pelan berfasa.

## Stack

Laravel 13 · PHP 8.4 · PostgreSQL 17 · Socialite (Google) · Queue & Scheduler (driver database) ·
Pest · Pint · Larastan · FrankenPHP (produksi)

## Mula (dev)

PHP tak perlu dipasang di komputer. Semua berjalan dalam Docker.

```bash
cp .env.example .env
docker compose up -d                 # db + app (http://localhost:8000) + worker + scheduler
./dc.sh php artisan key:generate
./dc.sh php artisan migrate --seed   # data rujukan + pengguna dev
```

- `./dc.sh <arahan>` menjalankan arahan dalam container PHP, contohnya `./dc.sh composer require ...`.
- S3 dev untuk fail bahan (RustFS, serasi S3; image MinIO tidak lagi diterbitkan): `docker compose --profile storage up -d`,
  kemudian sekali sahaja `./dc.sh php artisan bahan:sedia-bucket` (cipta bucket + CORS). Konsol di http://localhost:9001.
- Worker `worker-media` (queue `media`) menjana thumbnail, poster frame & preview video dengan FFmpeg.
- `vendor/` disimpan dalam named volume Docker supaya laju di Windows/macOS. Dependency dipasang
  automatik bila container `app` dimulakan.

### Pengguna dev

Bila `DEV_LOGIN=true` (dan `APP_ENV` bukan `production`), `POST /api/auth/dev-login` boleh login tanpa Google.
Seeder mencipta:

| Emel | Peranan |
|---|---|
| `superadmin.dev@moh.gov.my` | Superadmin |
| `penyelaras.dev@moh.gov.my` | Penyelaras Kesedaran |
| `stor.dev@moh.gov.my` | Pengurus Stor |
| `pegawai.dev@moh.gov.my` | Pegawai |

Emel `@moh.gov.my` lain yang login kali pertama akan masuk status **menunggu**.

## Semakan kualiti

```bash
./dc.sh vendor/bin/pint --test       # format
./dc.sh vendor/bin/phpstan analyse   # analisis statik (Larastan)
./dc.sh php artisan test             # Pest (guna DB skippf_test)
```

CI (`.github/workflows/ci.yml`) menjalankan ketiga-tiga semakan ini pada setiap push.

## Konfigurasi penting (`.env`)

| Kunci | Maksud |
|---|---|
| `FRONTEND_URL` | URL frontend yang dilihat pelayar. Redirect selepas login dihantar ke sini |
| `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` | OAuth client Google. Redirect URI: `{FRONTEND_URL}/api/auth/google/callback` |
| `ALLOWED_EMAIL_DOMAINS` | Domain emel dibenarkan, pisah koma (default `moh.gov.my`). Sementara: `moh.gov.my,gmail.com`. Domain Workspace wajib claim `hd`; Gmail disemak melalui `email_verified` |
| `SUPERADMIN_EMAILS` | Emel (pisah koma) yang automatik jadi superadmin aktif semasa login pertama |
| `SESSION_LIFETIME` | Tempoh sesi tidak aktif, dalam minit (default 480 = 8 jam) |
| `SESSION_SECURE_COOKIE` | Mesti `true` dalam produksi (HTTPS) |
| `DEV_LOGIN` | Aktifkan login dev. Sentiasa dimatikan bila `APP_ENV=production` |

## Keselamatan

- Login Google dihadkan kepada domain KKM dalam **dua lapisan**: parameter `hd` semasa redirect, kemudian
  semakan claim `hd`, `email_verified` dan domain emel di server.
- Pengguna baharu berstatus **menunggu** dan ditolak dari semua API kecuali `/api/me` sehingga diaktifkan.
- Nyahaktif pengguna memadam semua sesinya serta-merta (sesi disimpan dalam DB).
- RBAC disemak di server oleh middleware `role:` untuk setiap laluan.
- Sesi Laravel + CSRF (`X-XSRF-TOKEN`). Hanya laluan `api/auth/dev-login` dikecualikan, dan ia 404 dalam produksi.
- Audit log tidak boleh dikemas kini atau dipadam (dikuatkuasakan pada model).

## Kontrak API

Semua respons JSON. Ralat: `{ "error": "<kod>", "message": "<mesej BM>" }`, atau format validasi Laravel (422).

| Kod | Maksud |
|---|---|
| 401 | Tiada sesi |
| 403 | Akaun belum aktif / tiada kebenaran / domain ditolak |
| 404 | Tidak dijumpai |
| 409 | Nama pendua |
| 422 | Validasi gagal |

### Auth

| Kaedah | Laluan | Akses | Keterangan |
|---|---|---|---|
| GET | `/api/health` | awam | `{ ok: true }` |
| GET | `/api/auth/google/redirect` | awam | Redirect ke Google (`hd=moh.gov.my`) |
| GET | `/api/auth/google/callback` | awam | Redirect ke `{FRONTEND_URL}/dashboard`, `/menunggu` atau `/login?error=<kod>` |
| POST | `/api/auth/dev-login` | dev sahaja | Body `{ email, name? }` → `{ ok, status }`. 403 jika domain ditolak atau akaun dinyahaktif |
| POST | `/api/auth/logout` | sesi | Tamatkan sesi |
| GET | `/api/auth/csrf-cookie` | awam | Set cookie `XSRF-TOKEN` (204) |
| GET | `/api/auth/options` | awam | `{ domains: [...], google: bool }` untuk halaman login |

Kod ralat login: `domain_not_allowed`, `akaun_nyahaktif`, `access_denied`, `google_gagal`, `google_tidak_dikonfigurasi`.

### Pengguna semasa

`GET /api/me` (sesi; termasuk akaun belum aktif)

```json
{
  "user": {
    "id": "01J...", "name": "...", "email": "...@moh.gov.my", "image": null,
    "status": "menunggu | aktif | nyahaktif", "jawatan": null, "gred": null,
    "cawangan": { "id": "...", "nama": "Cawangan Penguatkuasaan Farmasi Pahang" }
  },
  "roles": ["superadmin", "penyelaras", "pengurus_stor", "pegawai"]
}
```

### Data rujukan

`{jenis}` = `jenis-event` · `daerah` · `lokasi` · `kategori-bahan` · `kategori-inventori`

| Kaedah | Laluan | Akses | Keterangan |
|---|---|---|---|
| GET | `/api/ref` | aktif | Senarai jenis rujukan |
| GET | `/api/ref/{jenis}` | aktif | `{ data: [{ id, nama, aktif, daerahId?, alamat? }] }`. `?semua=1` (superadmin) termasuk yang tidak aktif |
| POST | `/api/ref/{jenis}` | superadmin | Body `{ nama, aktif?, daerahId?, alamat? }` (`daerahId`/`alamat` untuk `lokasi` sahaja) → 201 |
| PATCH | `/api/ref/{jenis}/{id}` | superadmin | Medan sama, semuanya pilihan |

### Panel superadmin

| Kaedah | Laluan | Keterangan |
|---|---|---|
| GET | `/api/admin/users?status=&q=` | `{ data: [pengguna + peranan] }`. Tapis status, cari nama atau emel |
| PATCH | `/api/admin/users/{id}` | Body `{ status?, roles?, jawatan?, gred? }`. Aktifkan tanpa peranan → beri `pegawai`. Nyahaktif → tamatkan sesi. Superadmin tak boleh nyahaktif atau buang peranan superadmin sendiri (400 `self_lockout`) |
| GET | `/api/admin/audit-logs?tindakan=&userId=&dari=&hingga=&page=&pageSize=` | `{ data, page, pageSize, total }`. `tindakan` dipadan secara prefix (cth. `pengguna.`) |

### Event (Fasa 1)

Status: `cadangan` → `diluluskan` → `selesai` (bila laporan dihantar). `cadangan` → `ditolak` (+sebab) → disunting
pencipta → `cadangan`. `cadangan`/`diluluskan` → `dibatalkan` (+sebab). Penyemak = peranan `penyelaras` atau `superadmin`.

Keterlihatan: `diluluskan`/`selesai`/`dibatalkan` dilihat semua pegawai aktif dalam cawangan. `cadangan`/`ditolak`
hanya dilihat pencipta, PIC, pegawai terlibat dan penyemak (lain → 404).

| Kaedah | Laluan | Akses | Keterangan |
|---|---|---|---|
| GET | `/api/events?dari=&hingga=&status=&saya=1&q=` | aktif | `{ data: [ringkasan] }`. `dari`/`hingga` (ISO) = event yang bertindih julat. `saya=1` = saya pencipta/PIC/terlibat |
| POST | `/api/events` | aktif | Cipta cadangan → 201 `{ data, pertindihan }` |
| GET | `/api/events/{id}` | boleh lihat | Butiran + `pegawai`, `laporan`, `kebenaran: { edit, semak, batal, laporan }` |
| PUT | `/api/events/{id}` | `kebenaran.edit` | Borang penuh. Pencipta: semasa `cadangan`/`ditolak` (ditolak → dihantar semula). Penyemak: juga `diluluskan` |
| POST | `/api/events/{id}/lulus` | penyemak | `cadangan` sahaja (409 jika bukan) |
| POST | `/api/events/{id}/tolak` | penyemak | Body `{ sebab }` |
| POST | `/api/events/{id}/batal` | pencipta (cadangan) / penyemak | Body `{ sebab }` |
| POST | `/api/events/{id}/laporan` | PIC / penyemak | Selepas event tamat. Body `{ pesertaSebenar, ringkasan, isu? }` → status `selesai` |
| POST | `/api/events/semak-pertindihan` | aktif | Body `{ mula, tamat, picId, pegawaiIds[], kecualiId? }` → `{ data: [{ pegawai, event }] }` |
| GET | `/api/pegawai` | aktif | Pegawai aktif dalam cawangan `{ id, name, email, jawatan }` |

Body cipta/sunting: `{ nama, jenisEventId, mula, tamat, daerahId, lokasiId?, tempat? (wajib jika tiada lokasiId),
penganjur?, sasaranPeserta?, barangDiperlukan?, catatan?, picId, pegawaiIds[] }`. Masa dalam ISO 8601 dengan offset
(cth. `2027-01-15T09:00:00+08:00`); API memulangkan UTC. Pertindihan dikira terhadap event `cadangan`/`diluluskan` lain
yang melibatkan PIC atau pegawai yang sama. Ia amaran sahaja, bukan sekatan.

### Bahan (Fasa 1)

Fail tidak melalui backend: pelayar PUT terus ke storage (presigned URL), backend hanya menandatangani URL dan mengesahkan.
Fail > 16 MB dimuat naik secara multipart (bahagian 16 MB) dan boleh disambung.

| Kaedah | Laluan | Siapa | Nota |
|---|---|---|---|
| GET | `/api/bahan?q=&jenis=&status=&eventId=&daerahId=&pegawaiId=&kategoriId=&dari=&hingga=&saya=1&page=` | aktif | Galeri, 24 sehalaman `{ data, page, pageSize, total }`. Pegawai: `diluluskan` + milik sendiri. Draf tidak disenaraikan |
| GET | `/api/bahan/tetapan` | aktif | Had saiz & MIME dibenarkan ikut jenis |
| POST | `/api/bahan` | aktif | Metadata + `fail: { nama, saiz, mime }` → 201 `{ data (status draf), upload: { mod: tunggal\|multipart, saizBahagian, bilBahagian } }` |
| GET | `/api/bahan/{id}/upload` | pemilik draf | `{ upload, selesai: [{ bahagian, saiz }] }` (untuk sambung semula) |
| POST | `/api/bahan/{id}/upload/url` | pemilik draf | Body `{ bahagian: [n...] }` (maks 50) → `{ data: [{ bahagian, url }] }`. Mod tunggal: tanpa body |
| POST | `/api/bahan/{id}/upload/selesai` | pemilik draf | Sahkan saiz + jenis fail sebenar (magic bytes) → status `menunggu`, jana media. 409 jika belum lengkap, 422 `invalid_file` (fail dibuang) |
| DELETE | `/api/bahan/{id}/upload` | pemilik draf | Batal upload, buang semua |
| GET | `/api/bahan/{id}` | boleh lihat | Butiran + `lihatUrl` (signed, 60 min), `kebenaran: { edit, semak, padam, muatTurun }`. Dikira paparan jika diluluskan |
| PUT | `/api/bahan/{id}` | `kebenaran.edit` | Metadata sahaja. `ditolak` → `menunggu` semula |
| POST | `/api/bahan/{id}/lulus` · `/tolak` | penyemak | `menunggu` sahaja. Tolak: body `{ sebab }` |
| DELETE | `/api/bahan/{id}` | pemilik (belum lulus) / penyemak | Soft delete (fail kekal untuk audit) |
| GET | `/api/bahan/{id}/muat-turun` | boleh lihat | 302 ke signed URL (lampiran). Direkod |
| GET | `/api/events/{id}/bahan.zip` | boleh lihat event | ZIP semua bahan `diluluskan` event itu, distrim terus dari storage |

Body cipta/sunting: `{ tajuk, jenis (cipta sahaja: poster|gambar|video|dokumen), keterangan?, eventId? (event diluluskan/selesai),
tarikh (Y-m-d), daerahId, lokasiId?, tempat?, pegawaiIds[], kategoriIds[] (min 1, data rujukan kategori-bahan),
kebenaranGambar? (null = tiada orang awam, true/false) }`. Draf yang tidak disiapkan dibuang selepas 72 jam (`bahan:bersih-draf`, 03:00).

### Dashboard (Fasa 1)

| Kaedah | Laluan | Akses | Nota |
|---|---|---|---|
| GET | `/api/dashboard` | aktif | `{ eventAkanDatang[5], tugasan[], bahanTerbaru[4], penyelaras }` |

`tugasan[].jenis`: `laporan` (PIC, event diluluskan sudah tamat), `event_ditolak`, `bahan_ditolak`, `upload_tak_siap` (draf).
`penyelaras` (null bagi pegawai biasa): `eventMenunggu`, `bahanMenunggu`, `laporanLewat` (setiap satu `{ jumlah, senarai[5] }`)
dan `eventMingguIni` (Isnin–Ahad, waktu Malaysia).

### Tindakan dalam audit log

`auth.login`, `auth.logout`, `pengguna.status.{aktif|nyahaktif|menunggu}`, `pengguna.peranan.tukar`,
`pengguna.kemaskini`, `rujukan.cipta`, `rujukan.kemaskini`, `event.cipta`, `event.kemaskini`, `event.lulus`,
`event.tolak`, `event.batal`, `event.laporan`, `bahan.muat_naik`, `bahan.fail_ditolak`, `bahan.kemaskini`, `bahan.lulus`,
`bahan.tolak`, `bahan.padam`, `bahan.muat_turun`, `bahan.zip`. Setiap rekod menyimpan nilai `dari`/`ke` bila berkaitan.

## Staging

Staging berjalan di PC dan disambung ke Cloudflare melalui Tunnel + Workers VPC. Lihat [docs/staging.md](docs/staging.md).

## Produksi

```bash
docker build --target prod -t skippf-backend .
```

Container produksi menjalankan `migrate --force`, `db:seed --force` (data rujukan, idempotent) dan `optimize`, kemudian FrankenPHP pada port 8000.
Untuk worker dan scheduler, jalankan image yang sama dengan arahan `php artisan queue:work` dan `php artisan schedule:work`.
