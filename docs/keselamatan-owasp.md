# Semakan keselamatan OWASP Top 10 (2021) — v1.0

Disemak: 9–10 Dis 2026, kod cawangan `fasa-3` (backend & frontend), staging.
Kaedah: baca kod (laluan, controller, model), audit dependency, semakan header/cookie pada respons sebenar, ujian automatik.

| # | Kategori | Status | Bukti / tindakan |
|---|----------|--------|------------------|
| A01 | Kawalan akses | ✅ | Semua laluan `/api` di bawah `auth.api` (pengguna aktif sahaja); peranan melalui `role:` middleware. Setiap carian `{id}` diskop `cawangan_id` + `canView()` (Event, Bahan, Pinjaman, Inventori, Templat), slide diskop `user_id`. Tiada `$request->all()` ke model (mass assignment). Ujian akses dalam setiap fail Feature test. **Dibaiki:** mesej ralat pulangan pinjaman boleh dedah kod unit cawangan lain → kini diskop. |
| A02 | Kriptografi | ✅ | Cookie sesi `secure; httponly; samesite=lax`; XSRF `secure`. `APP_DEBUG=false` di staging/production. URL presigned R2 jangka pendek. Tiada fail rahsia dijejak git (hanya `*.example`). **Dibaiki:** HSTS ditambah pada frontend. |
| A03 | Suntikan | ✅ | SQL melalui query builder/binding; `selectRaw` hanya menyisip pemalar (zon masa). FFmpeg dipanggil dengan tatasusunan argumen (tiada shell). **Dibaiki:** eksport Excel — teks bermula `=` ditulis sebagai formula oleh openspout (suntikan formula); kini semua teks dipaksa sel teks + ujian regresi. |
| A04 | Reka bentuk tidak selamat | ✅ | Muat naik: senarai jenis dibenarkan + jenis sebenar dikesan dengan `finfo` (bukan sambungan sahaja); tiada SVG/HTML; had saiz. Had serentak jana slide (3) + throttle. **Dibaiki:** had kadar `berat` (10/min/pengguna) untuk ZIP & eksport Excel. |
| A05 | Salah konfigurasi | ✅ | CSRF (`preventRequestForgery`; hanya dev-login dikecualikan, dan dev-login 404 bila `DEV_LOGIN=false`). Ralat tidak dedah stack trace. **Dibaiki:** Content-Security-Policy pada frontend (`default-src 'self'`, `frame-ancestors 'none'`, `object-src 'none'`, storan R2 sahaja); backend tidak lagi hantar `X-Powered-By` (`expose_php=Off`). |
| A06 | Komponen rentan | ✅ | `composer audit`: tiada. `pnpm audit --prod`: 1 sederhana (terser, alat build OpenNext) → dipin `>=5.51.3`, kini tiada. Jalankan semula sebelum setiap keluaran. |
| A07 | Pengesahan | ✅ | Google OAuth dengan `state` (Socialite stateful); claim `hd` + `email_verified` disemak di server, bukan hint sahaja; senarai domain dibenarkan; pengguna baharu menunggu kelulusan; sesi dijana semula semasa log masuk, dimusnahkan semasa log keluar; throttle `auth` 30/min/IP. |
| A08 | Integriti perisian/data | ✅ | Tiada webhook/callback tanpa tandatangan; job queue hanya membawa ID (data dibaca semula dari DB); `unserialize` tidak digunakan. Dependency dikunci (`composer.lock`, `pnpm-lock.yaml`). |
| A09 | Log & pemantauan | ✅ | Audit log untuk log masuk/keluar, kelulusan/penolakan, perubahan peranan, muat naik/turun/padam, pinjaman, stok, SKU, tema & jana slide. **Dibaiki:** log masuk ditolak (domain/akaun) dan eksport Excel kini direkod. Tiada token/kata laluan dalam log. |
| A10 | SSRF | ✅ | Pelayan tidak mengambil URL daripada input pengguna. Akses storan hanya ke endpoint R2 yang ditetapkan dalam konfigurasi. |

## Baki risiko diterima

- **CSP `script-src 'unsafe-inline'`**: diperlukan oleh skrip hidrasi Next.js tanpa nonce. Dikurangkan oleh `default-src 'self'`, tiada sumber skrip luar, dan React mengekod output. Boleh dinaik taraf ke CSP ber-nonce kemudian.
- **Header `Server: FrankenPHP Caddy`** pada backend: tiada nombor versi; backend tidak didedahkan terus (melalui Cloudflare Tunnel).
- **E-mel notifikasi** masih `log` (ditangguhkan atas keputusan pemilik projek).

## Sebelum go-live (production `teamedia.pautanfarmasi.my`)

- [ ] `DEV_LOGIN=false`, `APP_DEBUG=false`, `APP_KEY` baharu khusus production, `SESSION_SECURE_COOKIE=true`
- [ ] `ALLOWED_EMAIL_DOMAINS` & `SUPERADMIN_EMAILS` production
- [ ] Kunci R2 production berasingan (bucket bahan & backup), CORS bucket hanya domain production
- [ ] Jangan tetapkan `STORAGE_DEV_ORIGIN` semasa build frontend production
- [ ] `composer audit` & `pnpm audit --prod` bersih
- [ ] Latihan pulih (`backup uji-pulih`) LULUS pada production
