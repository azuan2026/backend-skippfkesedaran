#!/bin/sh
# Backup PostgreSQL (pg_dump format custom, termampat) → /backups (setempat) + R2 (jika kunci ada),
# dan salinan fail media (bucket bahan → BACKUP_BUCKET/media/, tokokan, tiada padam).
#   backup              gelung: sekali semasa mula, kemudian setiap BACKUP_INTERVAL_SECONDS (default 24 jam)
#   backup once         sekali sahaja
#   backup uji-pulih    latihan pulih: muat turun dump terkini dari R2 → DB sementara → banding kiraan jadual → padam
# Pulih penuh: lihat docs/backup-pulih.md
set -eu
INTERVAL="${BACKUP_INTERVAL_SECONDS:-86400}"
KEEP_LOCAL_DAYS="${BACKUP_KEEP_LOCAL_DAYS:-7}"
export PGPASSWORD="$DB_PASSWORD"
# R2 belum sokong semua checksum lalai aws-cli terkini
export AWS_REQUEST_CHECKSUM_CALCULATION=WHEN_REQUIRED AWS_RESPONSE_CHECKSUM_VALIDATION=WHEN_REQUIRED

ada_r2() { [ -n "${AWS_ACCESS_KEY_ID:-}" ] && [ -n "${AWS_SECRET_ACCESS_KEY:-}" ] && [ -n "${BACKUP_BUCKET:-}" ]; }
s3() { aws s3 "$@" --endpoint-url "$AWS_ENDPOINT" --region auto --only-show-errors; }

run() {
  ts=$(date -u +%Y%m%dT%H%M%SZ)
  f="/backups/skippf-$ts.dump"
  pg_dump -h "$DB_HOST" -p "${DB_PORT:-5432}" -U "$DB_USERNAME" -d "$DB_DATABASE" -Fc -f "$f.tmp"
  mv "$f.tmp" "$f"
  echo "[backup] $(date -u +%FT%TZ) $f ($(du -h "$f" | cut -f1))"
  if ada_r2; then
    s3 cp "$f" "s3://$BACKUP_BUCKET/db/$(basename "$f")"
    echo "[backup] dimuat naik ke r2://$BACKUP_BUCKET/db/"
    # BACKUP_MEDIA: semua (lalai) | tanpa-video (jimat storan: video tidak disalin) | tiada
    mod="${BACKUP_MEDIA:-semua}"
    if [ -n "${AWS_BUCKET:-}" ] && [ "$mod" != "tiada" ]; then
      # Salinan media (tokokan): fail yang dipadam dalam aplikasi kekal dalam backup
      if [ "$mod" = "tanpa-video" ]; then
        s3 sync "s3://$AWS_BUCKET" "s3://$BACKUP_BUCKET/media/"           --exclude "*.mp4" --exclude "*.mov" --exclude "*.webm" --exclude "*.mkv" --exclude "*.3gp" --exclude "slide/*"
      else
        s3 sync "s3://$AWS_BUCKET" "s3://$BACKUP_BUCKET/media/"
      fi
      echo "[backup] media ($mod) disegerakkan ke r2://$BACKUP_BUCKET/media/"
    fi
  else
    echo "[backup] AMARAN: kunci R2 belum diisi, backup hanya disimpan setempat"
  fi
  find /backups -name '*.dump' -mtime +"$KEEP_LOCAL_DAYS" -delete
}

kiraan() { # $1 = nama DB → "jadual kiraan" disusun
  for t in $(psql -h "$DB_HOST" -p "${DB_PORT:-5432}" -U "$DB_USERNAME" -d "$1" -Atc \
    "select tablename from pg_tables where schemaname='public' order by 1"); do
    echo "$t $(psql -h "$DB_HOST" -p "${DB_PORT:-5432}" -U "$DB_USERNAME" -d "$1" -Atc "select count(*) from \"$t\"")"
  done
}

uji_pulih() {
  mula=$(date +%s)
  run
  tmp=/tmp/pulih.dump
  if ada_r2; then
    k=$(aws s3 ls "s3://$BACKUP_BUCKET/db/" --endpoint-url "$AWS_ENDPOINT" --region auto | sort | tail -1 | awk '{print $4}')
    s3 cp "s3://$BACKUP_BUCKET/db/$k" "$tmp"
    echo "[pulih] sumber: r2://$BACKUP_BUCKET/db/$k"
  else
    cp "$(ls -t /backups/*.dump | head -1)" "$tmp"
    echo "[pulih] sumber: setempat (tiada R2)"
  fi
  db="${DB_DATABASE}_uji_pulih"
  dropdb -h "$DB_HOST" -p "${DB_PORT:-5432}" -U "$DB_USERNAME" --if-exists "$db"
  createdb -h "$DB_HOST" -p "${DB_PORT:-5432}" -U "$DB_USERNAME" "$db"
  pg_restore -h "$DB_HOST" -p "${DB_PORT:-5432}" -U "$DB_USERNAME" -d "$db" --no-owner --exit-on-error "$tmp"
  kiraan "$DB_DATABASE" > /tmp/asal.txt
  kiraan "$db" > /tmp/pulih.txt
  dropdb -h "$DB_HOST" -p "${DB_PORT:-5432}" -U "$DB_USERNAME" "$db"
  rm -f "$tmp"
  jadual=$(wc -l < /tmp/asal.txt)
  baris=$(awk '{s+=$2} END {print s}' /tmp/pulih.txt)
  if diff /tmp/asal.txt /tmp/pulih.txt >/dev/null; then
    echo "[pulih] LULUS: $jadual jadual, $baris baris sepadan dengan DB semasa ($(($(date +%s) - mula)) s)"
  else
    echo "[pulih] GAGAL: kiraan berbeza (jadual DB semasa | dipulih)"
    diff /tmp/asal.txt /tmp/pulih.txt || true
    exit 1
  fi
  if ada_r2 && [ -n "${AWS_BUCKET:-}" ]; then
    a=$(aws s3 ls "s3://$AWS_BUCKET" --recursive --endpoint-url "$AWS_ENDPOINT" --region auto | wc -l)
    b=$(aws s3 ls "s3://$BACKUP_BUCKET/media/" --recursive --endpoint-url "$AWS_ENDPOINT" --region auto | wc -l)
    echo "[pulih] media: $a objek dalam bucket bahan, $b objek dalam backup media"
    [ "$b" -ge "$a" ] || { echo "[pulih] GAGAL: backup media tidak lengkap"; exit 1; }
  fi
}

case "${1:-}" in
  once) run; exit 0 ;;
  uji-pulih) uji_pulih; exit 0 ;;
esac
until pg_isready -q -h "$DB_HOST" -p "${DB_PORT:-5432}" -U "$DB_USERNAME"; do sleep 2; done
while true; do
  run || echo "[backup] GAGAL (akan cuba lagi pada kitaran seterusnya)"
  sleep "$INTERVAL"
done
