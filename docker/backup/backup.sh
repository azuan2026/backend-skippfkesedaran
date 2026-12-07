#!/bin/sh
# Backup PostgreSQL (pg_dump format custom, termampat) → /backups (setempat) + R2 (jika kunci ada).
#   backup         gelung: sekali semasa mula, kemudian setiap BACKUP_INTERVAL_SECONDS (default 24 jam)
#   backup once    sekali sahaja
# Pulih:  pg_restore --clean --if-exists -h db -U skippf -d skippf /backups/<fail>.dump
set -eu
INTERVAL="${BACKUP_INTERVAL_SECONDS:-86400}"
KEEP_LOCAL_DAYS="${BACKUP_KEEP_LOCAL_DAYS:-7}"
export PGPASSWORD="$DB_PASSWORD"
# R2 belum sokong semua checksum lalai aws-cli terkini
export AWS_REQUEST_CHECKSUM_CALCULATION=WHEN_REQUIRED AWS_RESPONSE_CHECKSUM_VALIDATION=WHEN_REQUIRED

run() {
  ts=$(date -u +%Y%m%dT%H%M%SZ)
  f="/backups/skippf-$ts.dump"
  pg_dump -h "$DB_HOST" -U "$DB_USERNAME" -d "$DB_DATABASE" -Fc -f "$f.tmp"
  mv "$f.tmp" "$f"
  echo "[backup] $(date -u +%FT%TZ) $f ($(du -h "$f" | cut -f1))"
  if [ -n "${AWS_ACCESS_KEY_ID:-}" ] && [ -n "${AWS_SECRET_ACCESS_KEY:-}" ] && [ -n "${BACKUP_BUCKET:-}" ]; then
    aws s3 cp "$f" "s3://$BACKUP_BUCKET/db/$(basename "$f")" \
      --endpoint-url "$AWS_ENDPOINT" --region auto --only-show-errors
    echo "[backup] dimuat naik ke r2://$BACKUP_BUCKET/db/"
  else
    echo "[backup] AMARAN: kunci R2 belum diisi, backup hanya disimpan setempat"
  fi
  find /backups -name '*.dump' -mtime +"$KEEP_LOCAL_DAYS" -delete
}

if [ "${1:-}" = "once" ]; then run; exit 0; fi
until pg_isready -q -h "$DB_HOST" -U "$DB_USERNAME"; do sleep 2; done
while true; do
  run || echo "[backup] GAGAL (akan cuba lagi pada kitaran seterusnya)"
  sleep "$INTERVAL"
done
