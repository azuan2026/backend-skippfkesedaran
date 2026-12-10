# syntax=docker/dockerfile:1

# ── Asas: FrankenPHP + PHP 8.4 ───────────────────────────────────────────────
FROM dunglas/frankenphp:1-php8.4 AS base
RUN install-php-extensions pdo_pgsql pgsql intl zip bcmath pcntl opcache gd exif
# FFmpeg: poster frame & preview video (queue worker, Fasa 1)
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app

# ── Dev: kod di-mount dari host, dijalankan oleh docker compose ─────────────
FROM base AS dev
COPY docker/php-dev.ini $PHP_INI_DIR/conf.d/zz-dev.ini
COPY docker/dev-entrypoint.sh /usr/local/bin/dev-entrypoint
RUN chmod +x /usr/local/bin/dev-entrypoint
# Beberapa worker supaya request serentak (cth. SSR + fetch klien) tak beratur
ENV PHP_CLI_SERVER_WORKERS=4
ENTRYPOINT ["dev-entrypoint"]
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]

# ── Produksi ─────────────────────────────────────────────────────────────────
FROM base AS prod
ENV APP_ENV=production APP_DEBUG=false SERVER_NAME=:8000
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
RUN echo 'expose_php=Off' > "$PHP_INI_DIR/conf.d/zz-keselamatan.ini"
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
RUN composer dump-autoload --optimize --no-dev \
    && rm -f .env \
    && chown -R www-data:www-data storage bootstrap/cache /data/caddy /config/caddy
USER www-data
EXPOSE 8000
# Ganti healthcheck lalai FrankenPHP (port admin Caddy 2019, dimatikan dalam php-server)
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 CMD curl -fsS http://localhost:8000/up || exit 1
# Migrasi + data rujukan (idempotent) + cache konfigurasi semasa mula, kemudian hidangkan melalui FrankenPHP
CMD ["sh", "-c", "php artisan migrate --force && php artisan db:seed --force && php artisan optimize && frankenphp php-server --root public --listen :8000"]

# ── Production di Cloudflare Containers (stage terakhir: dibina oleh `wrangler deploy`) ──
# Satu container: web (FrankenPHP) + 2 queue worker. Scheduler & backup dicetus oleh Cron Trigger
# Worker `cloudflare/` (lihat docs/production-cloudflare.md). docker-compose kekal guna target `prod`.
FROM prod AS cloudflare
USER root
RUN apt-get update \
    && apt-get install -y --no-install-recommends postgresql-client awscli procps \
    && rm -rf /var/lib/apt/lists/*
COPY docker/backup/backup.sh /usr/local/bin/backup
COPY docker/cloudflare/mula.sh /usr/local/bin/mula
RUN chmod +x /usr/local/bin/backup /usr/local/bin/mula && mkdir -p /backups && chown www-data:www-data /backups
USER www-data
HEALTHCHECK NONE
CMD ["mula"]
