#!/bin/sh
# Titik masuk container production (Cloudflare Containers).
# DB luaran (Postgres terurus), fail di R2: container tiada keadaan & boleh dimulakan semula bila-bila.
set -eu

php artisan migrate --force
php artisan db:seed --force
php artisan optimize
# Status pinjaman lewat dikemas kini setiap kali container bangun (selain jadual Cron Trigger)
php artisan pinjaman:semak-lewat || true

# Gelung pekerja berjalan dalam subshell: isyarat tutup dikongsi melalui fail penanda
HENTI=/tmp/henti
pekerja() { # mula semula pekerja jika terhenti (cth. had memori), kecuali semasa container ditutup
  while [ ! -e "$HENTI" ]; do php artisan "$@" || true; [ -e "$HENTI" ] || sleep 2; done
}
pekerja queue:work --tries=3 --sleep=3 --max-time=3600 &
pekerja queue:work database-media --queue=media --timeout=3600 --tries=2 --sleep=3 --max-time=7200 &

frankenphp php-server --root public --listen :8000 &
web=$!

tutup() {
  touch "$HENTI"
  # Pekerja queue menghabiskan job semasa sebelum keluar (SIGTERM)
  pkill -TERM -f "artisan queue:work" 2>/dev/null || true
  kill -TERM "$web" 2>/dev/null || true
}
trap tutup TERM INT
wait "$web" || true
tutup
wait
