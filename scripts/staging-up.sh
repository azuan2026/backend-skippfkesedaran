#!/usr/bin/env sh
# Hidupkan staging di PC: backend (Docker) + Cloudflare Tunnel.
# Frontend: https://skippf-kesedaran.misi-tobats.workers.dev  (Ctrl+C untuk hentikan tunnel)
set -e
cd "$(dirname "$0")/.."
[ -f .env.staging ] || { echo "Tiada .env.staging. Salin dari .env.staging.example dahulu."; exit 1; }
docker compose -p skippf-staging -f docker-compose.staging.yml --env-file .env.staging up -d --build
echo "Menunggu backend di 127.0.0.1:8100 ..."
until curl -fsS -o /dev/null http://127.0.0.1:8100/api/health; do sleep 2; done
echo "Backend sedia. Memulakan tunnel (kali pertama: cloudflared dimuat turun)..."
exec npx -y wrangler@4 tunnel run 40ae2a61-be99-4f37-b186-e68be02bb3f8
