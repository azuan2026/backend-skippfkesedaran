#!/bin/sh
# Entrypoint dev: vendor disimpan dalam named volume (bukan bind mount Windows/macOS)
# supaya autoload laju. Pasang dependency jika volume masih kosong / composer.lock berubah.
set -e
if [ ! -f vendor/autoload.php ] || [ composer.lock -nt vendor/.installed ]; then
  composer install --no-interaction --prefer-dist
  touch vendor/.installed
fi
exec "$@"
