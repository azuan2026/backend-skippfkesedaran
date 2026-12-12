/**
 * Jana SQL pulih daripada backup D1 (manifest + fail jadual JSON).
 * Tiada import: fail ini turut dijalankan terus oleh Node (`scripts/pulih-d1.ts`) dan oleh ujian Vitest.
 *
 * Susunan: PRAGMA defer_foreign_keys → CREATE TABLE (skema asal) → INSERT data → CREATE INDEX/TRIGGER.
 * Indeks & pencetus dicipta selepas data supaya pencetus append-only tidak menghalang pemulihan.
 * Sasaran mestilah pangkalan data KOSONG (D1 baharu atau `--local` bersih).
 */

export type JadualManifest = { nama: string; sql: string; lajur: string[]; baris: number; fail: string };
export type Manifest = {
  versi: 1;
  tarikh: string;
  dicipta: string;
  appEnv: string;
  jadual: JadualManifest[];
  skemaLain: { jenis: string; nama: string; sql: string }[];
};
export type FailJadual = { jadual: string; lajur: string[]; baris: unknown[][] };

/** Had panjang satu pernyataan (D1: 100 KB) — beri ruang. */
const HAD_PERNYATAAN = 90_000;

export function nilaiSql(v: unknown): string {
  if (v === null || v === undefined) return "NULL";
  if (typeof v === "number") {
    if (!Number.isFinite(v)) throw new Error(`Nilai nombor tidak sah: ${v}`);
    return String(v);
  }
  if (typeof v === "boolean") return v ? "1" : "0";
  if (typeof v === "string") return `'${v.replace(/'/g, "''")}'`;
  throw new Error(`Jenis nilai tidak disokong: ${typeof v}`);
}

const pengenal = (n: string) => `"${n.replace(/"/g, '""')}"`;

/** INSERT berbilang baris, dipecah supaya setiap pernyataan < HAD_PERNYATAAN. */
export function sisipan(fail: FailJadual): string[] {
  if (!fail.baris.length) return [];
  const kepala = `INSERT INTO ${pengenal(fail.jadual)} (${fail.lajur.map(pengenal).join(", ")}) VALUES `;
  const hasil: string[] = [];
  let semasa: string[] = [];
  let panjang = kepala.length;
  for (const b of fail.baris) {
    if (b.length !== fail.lajur.length) throw new Error(`Bilangan lajur tidak sepadan dalam jadual ${fail.jadual}.`);
    const t = `(${b.map(nilaiSql).join(", ")})`;
    if (semasa.length && panjang + t.length + 2 > HAD_PERNYATAAN) {
      hasil.push(`${kepala}${semasa.join(", ")};`);
      semasa = [];
      panjang = kepala.length;
    }
    semasa.push(t);
    panjang += t.length + 2;
  }
  if (semasa.length) hasil.push(`${kepala}${semasa.join(", ")};`);
  return hasil;
}

/** Senarai pernyataan SQL pulih penuh. `fail` = kandungan setiap fail jadual ikut nama jadual. */
export function janaPulih(m: Manifest, fail: Record<string, FailJadual>): string[] {
  if (m.versi !== 1) throw new Error(`Versi manifest tidak disokong: ${m.versi}`);
  const out = ["PRAGMA defer_foreign_keys = on;"];
  for (const j of m.jadual) out.push(`${j.sql.trim().replace(/;$/, "")};`);
  for (const j of m.jadual) {
    const f = fail[j.nama];
    if (!f) throw new Error(`Fail data jadual ${j.nama} tiada.`);
    if (f.baris.length !== j.baris) throw new Error(`Jadual ${j.nama}: ${f.baris.length} baris, manifest kata ${j.baris}.`);
    out.push(...sisipan(f));
  }
  for (const s of m.skemaLain) out.push(`${s.sql.trim().replace(/;$/, "")};`);
  return out;
}
