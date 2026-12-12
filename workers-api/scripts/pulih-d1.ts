#!/usr/bin/env node
/**
 * Jana fail SQL pulih daripada backup D1 dalam R2 (atau folder tempatan).
 * Node ≥ 23.6 (jalan terus .ts). Tiada kebergantungan selain wrangler (untuk muat turun dari R2).
 *
 *   node scripts/pulih-d1.ts --bucket skippf-backup-prod --prefix d1/2026-12-13T0200/ --keluar pulih.sql
 *   node scripts/pulih-d1.ts --dari ./backup-tempatan --keluar pulih.sql     # folder berisi manifest.json + <jadual>.json
 *   Senarai backup: pnpm wrangler d1 execute <db> --remote --command "SELECT prefix, status, bil_baris FROM backup_log ORDER BY id DESC LIMIT 30"
 *
 * Kemudian (pangkalan data BAHARU/KOSONG sahaja):
 *   pnpm wrangler d1 execute <db-baharu> --remote --file pulih.sql
 * Lihat docs/backup-pulih-workers.md.
 */
import { execFileSync } from "node:child_process";
import { mkdtempSync, readFileSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { parseArgs } from "node:util";
import { janaPulih, type FailJadual, type Manifest } from "../src/lib/pulih.ts";

const { values: a } = parseArgs({
  options: {
    bucket: { type: "string" },
    prefix: { type: "string" },
    dari: { type: "string" },
    keluar: { type: "string", default: "pulih.sql" },
    tempatan: { type: "boolean", default: false }, // R2 setempat (wrangler dev) dan bukan --remote
  },
});

const wrangler = (args: string[]) =>
  execFileSync(process.platform === "win32" ? "pnpm.cmd" : "pnpm", ["exec", "wrangler", ...args], {
    encoding: "utf8", stdio: ["ignore", "pipe", "inherit"], shell: process.platform === "win32",
  });

const lokasi = a.tempatan ? "--local" : "--remote";

let baca: (nama: string) => string;
if (a.dari) {
  baca = (nama) => readFileSync(join(a.dari!, nama), "utf8");
} else {
  if (!a.bucket || !a.prefix) throw new Error("Beri --dari <folder> atau --bucket <nama> --prefix d1/<cap>/");
  const tmp = mkdtempSync(join(tmpdir(), "pulih-d1-"));
  const prefix = a.prefix.endsWith("/") ? a.prefix : `${a.prefix}/`;
  baca = (nama) => {
    const f = join(tmp, nama);
    wrangler(["r2", "object", "get", `${a.bucket}/${prefix}${nama}`, "--file", f, lokasi]);
    return readFileSync(f, "utf8");
  };
}

const manifest = JSON.parse(baca("manifest.json")) as Manifest;
const fail: Record<string, FailJadual> = {};
for (const j of manifest.jadual) fail[j.nama] = JSON.parse(baca(j.fail)) as FailJadual;
const sql = janaPulih(manifest, fail);
writeFileSync(a.keluar!, sql.join("\n") + "\n", "utf8");

const baris = manifest.jadual.reduce((n, j) => n + j.baris, 0);
console.log(`Backup ${manifest.tarikh} (${manifest.appEnv}, dicipta ${manifest.dicipta}): ${manifest.jadual.length} jadual, ${baris} baris.`);
console.log(`SQL pulih ditulis ke ${a.keluar} (${sql.length} pernyataan).`);
for (const j of manifest.jadual) if (j.baris) console.log(`  ${j.nama.padEnd(28)} ${j.baris}`);
