# Backup & pulih — Workers + D1 + R2 (pelan percuma)

Menggantikan `docs/backup-pulih.md` (pg_dump Laravel) untuk backend `workers-api/`.

## Lapisan perlindungan

| Lapisan | Apa | Tempoh | Guna bila |
|---|---|---|---|
| **D1 Time Travel** | Terbina dalam D1, pulih ke mana-mana minit | 7 hari (pelan percuma) | Kesilapan baru-baru ini (data terpadam, migrasi rosak) — **pilihan pertama** |
| **Backup harian ke R2** | Cron 02:00 MYT → bucket `skippf-backup-{staging,prod}`, prefix `d1/<YYYY-MM-DD>T<HHMM>/` | 30 hari (cron 03:00 + lifecycle bucket) | Lebih 7 hari, atau DB hilang/terpadam |
| **Backup manual** | `POST /api/admin/backup` (superadmin) | 30 hari | Sebelum migrasi besar / latihan pulih |
| **Fail R2 bahan** | Objek R2 tidak dipadam semasa padam lembut | — | Fail bahan/templat/slide kekal walaupun rekod D1 dipulihkan |

Isi backup: setiap jadual sebagai `<jadual>.json` (`{"jadual","lajur","baris":[[...]]}`) + `manifest.json`
(skema SQL asal, indeks, pencetus, bilangan baris). `manifest.json` ditulis terakhir — tanpanya backup tidak lengkap.
Jadual `sessions` disalin skema sahaja (pengguna log masuk semula). Saiz backup dikira dalam kuota storan (`/api/storan`).
Status setiap backup dalam jadual `backup_log` (`siap` / `gagal` / `dibuang`); backup gagal membuang objek separanya.

Had: JSON dijana oleh D1 (`json_group_array`), Worker hanya menyalur — CPU kecil. Sesuai untuk DB hingga ~puluhan MB.
Jika DB melebihi ~50 MB, guna eksport D1 rasmi (`wrangler d1 export skippf-prod --remote --output backup.sql`) secara berkala.

## Semak backup berjalan

```bash
cd workers-api
pnpm wrangler d1 execute skippf-prod --remote --env production \
  --command "SELECT id, prefix, status, bil_jadual, bil_baris, saiz, mesej FROM backup_log ORDER BY id DESC LIMIT 10"
```

Log cron: dashboard Cloudflare → Workers → `skippf-api` → Observability, cari `[jadual] backup:d1`.

## Pulih A — Time Travel (≤ 7 hari)

```bash
pnpm wrangler d1 time-travel info skippf-prod --env production                         # bookmark semasa
pnpm wrangler d1 time-travel restore skippf-prod --env production --timestamp=2026-12-20T01:00:00Z
```

Pulih ini menulis ganti DB yang sama (bookmark sebelum pulih dicetak — simpan untuk undur).

## Pulih B — dari backup R2 (≤ 30 hari)

Sentiasa pulih ke **DB baharu**, semak, kemudian tukar binding. DB asal tidak disentuh.

```bash
cd workers-api
# 1. Pilih backup (status 'siap')
pnpm wrangler d1 execute skippf-prod --remote --env production \
  --command "SELECT prefix, bil_baris, created_at FROM backup_log WHERE status='siap' ORDER BY id DESC LIMIT 30"

# 2. Jana SQL pulih (muat turun manifest + fail jadual dari R2; ~8 s setiap fail)
node scripts/pulih-d1.ts --bucket skippf-backup-prod --prefix d1/2026-12-13T0200/ --keluar pulih.sql
#    atau dari folder yang dimuat turun melalui dashboard R2:
node scripts/pulih-d1.ts --dari ./d1-2026-12-13T0200 --keluar pulih.sql

# 3. DB baharu + import
#    Pelan percuma: had 10 DB D1 setiap akaun — jika penuh, padam DB tidak digunakan dahulu,
#    atau semak dulu secara setempat: wrangler d1 execute DB --local --persist-to ./pulih-semak --file pulih.sql
pnpm wrangler d1 create skippf-prod-pulih --location apac
pnpm wrangler d1 execute skippf-prod-pulih --remote --file pulih.sql

# 4. Semak bilangan baris (bandingkan dengan output langkah 2)
pnpm wrangler d1 execute skippf-prod-pulih --remote --command "SELECT COUNT(*) FROM users"

# 5. Tukar database_id env production dalam wrangler.jsonc kepada ID DB baharu, kemudian:
pnpm wrangler deploy --env production
pnpm wrangler d1 migrations apply DB --remote --env production   # migrasi selepas tarikh backup (jika ada)
```

SQL pulih: `PRAGMA defer_foreign_keys` → `CREATE TABLE` (skema asal) → `INSERT` (≤ 90 KB setiap pernyataan) →
indeks & pencetus (dicipta selepas data supaya pencetus append-only tidak menghalang). Jadual `d1_migrations` turut
dipulihkan, jadi `migrations apply` hanya menjalankan migrasi yang lebih baharu daripada backup.

## Latihan pulih (rekod)

| Tarikh | Di mana | Hasil |
|---|---|---|
| 12 Dis 2026 | Vitest (`test/backup.test.ts`) | ~1 250 baris merentas 3 pusingan; DB dikosongkan → pulih → semua jadual sama tepat, indeks & pencetus sama, pencetus append-only aktif, log masuk berfungsi. Dijalankan setiap `pnpm test`. |
| 12 Dis 2026 | `wrangler dev --test-scheduled` (D1 setempat berdata E2E) → cron 02:00 MYT → `scripts/pulih-d1.ts --tempatan` → D1 setempat kosong (`--persist-to`) | Backup 36 jadual / 315 baris / 77 KB. SQL 100 pernyataan diimport tanpa ralat. Bilangan baris 35/35 jadual sama, 61 indeks+pencetus sama, pencetus audit menolak DELETE, `migrations apply` → tiada migrasi tertunggak. Masa muat turun ~5 min (37 fail × ~8 s). |
