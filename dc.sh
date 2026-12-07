#!/usr/bin/env sh
# Jalankan arahan dalam container PHP 8.4 (tanpa pasang PHP di host).
# Contoh: ./dc.sh php artisan migrate   |   ./dc.sh composer install
exec docker compose run --rm app "$@"
