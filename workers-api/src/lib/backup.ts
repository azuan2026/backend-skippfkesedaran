import { kiniMs, sekarang } from "./asas";
import { MYT_MS } from "./masa";
import type { JadualManifest, Manifest } from "./pulih";

/**
 * Backup harian D1 → R2 (binding BACKUP), prefix `d1/<YYYY-MM-DD>T<HHMM>/`:
 *   <jadual>.json  — {"jadual","lajur","baris":[[...],...]}
 *   manifest.json  — skema (SQL asal), lajur & bilangan baris; ditulis TERAKHIR (backup lengkap).
 *
 * Had pelan percuma (CPU 10 ms): JSON dijana oleh D1 sendiri (`json_group_array(json_array(...))`),
 * Worker hanya menyalurkan rentetan ke R2. Setiap pusingan ialah satu `batch` (satu transaksi), jadi
 * jadual kecil disalin daripada satu syot yang konsisten; baris baharu selepas pusingan pertama diabaikan
 * (had rowid ditetapkan pada pusingan pertama).
 *
 * Simpanan 30 hari (cron 03:00) + lifecycle 30 hari pada bucket. D1 Time Travel (7 hari) kekal sebagai
 * pilihan pertama untuk pemulihan segera — lihat docs/backup-pulih-workers.md.
 */

/** `dikecualikan`: skema disalin, data tidak (sesi log masuk — pengguna log masuk semula selepas pulih). */
export const BACKUP = { simpanHari: 30, barisSePusingan: 500, dikecualikan: ["sessions"] };

type Jadual = { nama: string; sql: string; lajur: string[] };
type Hasil = { j: string; n: number; akhir: number | null; had: number | null };

const pengenal = (n: string) => `"${n.replace(/"/g, '""')}"`;

/** Cap masa MYT untuk prefix: 2026-12-12T0200. */
function capMasa(ms: number) {
  const s = new Date(ms + MYT_MS).toISOString();
  return { tarikh: s.slice(0, 10), cap: `${s.slice(0, 10)}T${s.slice(11, 13)}${s.slice(14, 16)}` };
}

async function senaraiJadual(db: D1Database): Promise<{ jadual: Jadual[]; skemaLain: Manifest["skemaLain"] }> {
  const r = await db.prepare(
    `SELECT type, name, sql FROM sqlite_master
      WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' AND name NOT LIKE '_cf_%'
        AND type IN ('table','index','trigger','view') ORDER BY rowid`,
  ).all<{ type: string; name: string; sql: string }>();
  const meja = r.results.filter((t) => t.type === "table");
  const info = meja.length ? await db.batch(meja.map((t) => db.prepare(`PRAGMA table_info(${pengenal(t.name)})`))) : [];
  const jadual = meja.map((t, i) => ({
    nama: t.name, sql: t.sql,
    lajur: (info[i]!.results as { cid: number; name: string }[]).sort((a, b) => a.cid - b.cid).map((c) => c.name),
  }));
  const ada = new Set(jadual.map((j) => j.nama));
  const skemaLain = r.results
    .filter((t) => t.type !== "table" && (t.type === "view" || ada.has(jadualBagi(t.sql) ?? "")))
    .map((t) => ({ jenis: t.type, nama: t.name, sql: t.sql }));
  return { jadual, skemaLain };
}

/** Nama jadual sasaran bagi CREATE INDEX/TRIGGER (`... ON <jadual>`). */
function jadualBagi(sql: string): string | null {
  const m = /\bON\s+"?([A-Za-z0-9_]+)"?/i.exec(sql);
  return m ? m[1]! : null;
}

function pernyataanCebisan(db: D1Database, j: Jadual, selepas: number, had: number | null) {
  const lajur = j.lajur.map(pengenal).join(", ");
  const syarat = had === null ? "rowid > ?1" : "rowid > ?1 AND rowid <= ?2";
  return db.prepare(
    `SELECT json_group_array(json_array(${lajur})) AS j, COUNT(*) AS n, MAX(_r) AS akhir,
            (SELECT MAX(rowid) FROM ${pengenal(j.nama)}) AS had
       FROM (SELECT rowid AS _r, * FROM ${pengenal(j.nama)} WHERE ${syarat} ORDER BY rowid LIMIT ${BACKUP.barisSePusingan})`,
  ).bind(...(had === null ? [selepas] : [selepas, had]));
}

export type RingkasanBackup = { id: number; prefix: string; status: "siap" | "gagal"; bilJadual: number; bilBaris: number; saiz: number; mesej?: string };

/** Jalankan satu backup penuh. `userId` null = cron. */
export async function backupD1(env: Env, userId: string | null = null): Promise<RingkasanBackup> {
  const db = env.DB;
  const { tarikh, cap } = capMasa(kiniMs());
  const prefix = `d1/${cap}/`;
  const log = await db.prepare(
    "INSERT INTO backup_log (tarikh, prefix, status, user_id, created_at, updated_at) VALUES (?, ?, 'diproses', ?, ?, ?) RETURNING id",
  ).bind(tarikh, prefix, userId, sekarang(), sekarang()).first<{ id: number }>();
  const id = log!.id;
  let saiz = 0;
  try {
    const { jadual, skemaLain } = await senaraiJadual(db);
    const cebisan = new Map<string, string[]>(jadual.map((j) => [j.nama, []]));
    const bil = new Map<string, number>(jadual.map((j) => [j.nama, 0]));
    const had = new Map<string, number | null>();
    let tertunggak = jadual.filter((j) => !BACKUP.dikecualikan.includes(j.nama)).map((j) => ({ j, selepas: 0 }));
    while (tertunggak.length) {
      const pusingan = await db.batch(tertunggak.map((t) => pernyataanCebisan(db, t.j, t.selepas, had.get(t.j.nama) ?? null)));
      const seterusnya: typeof tertunggak = [];
      tertunggak.forEach((t, i) => {
        const h = pusingan[i]!.results[0] as Hasil;
        if (!had.has(t.j.nama)) had.set(t.j.nama, h.had ?? 0); // syot pusingan pertama
        if (h.n > 0) {
          cebisan.get(t.j.nama)!.push(h.j.slice(1, -1));
          bil.set(t.j.nama, bil.get(t.j.nama)! + h.n);
        }
        if (h.n === BACKUP.barisSePusingan && (h.akhir ?? 0) < (had.get(t.j.nama) ?? 0)) seterusnya.push({ j: t.j, selepas: h.akhir! });
      });
      tertunggak = seterusnya;
    }

    const isi: JadualManifest[] = [];
    for (const j of jadual) {
      const fail = `${j.nama}.json`;
      const badan = `{"jadual":${JSON.stringify(j.nama)},"lajur":${JSON.stringify(j.lajur)},"baris":[${cebisan.get(j.nama)!.join(",")}]}`;
      const obj = await env.BACKUP.put(prefix + fail, badan, { httpMetadata: { contentType: "application/json" } });
      saiz += obj?.size ?? 0;
      isi.push({ nama: j.nama, sql: j.sql, lajur: j.lajur, baris: bil.get(j.nama)!, fail });
    }
    const manifest: Manifest = { versi: 1, tarikh, dicipta: sekarang(), appEnv: env.APP_ENV, jadual: isi, skemaLain };
    const m = await env.BACKUP.put(prefix + "manifest.json", JSON.stringify(manifest), { httpMetadata: { contentType: "application/json" } });
    saiz += m?.size ?? 0;
    const bilBaris = isi.reduce((a, j) => a + j.baris, 0);
    await db.prepare("UPDATE backup_log SET status = 'siap', bil_jadual = ?, bil_baris = ?, saiz = ?, updated_at = ? WHERE id = ?")
      .bind(isi.length, bilBaris, saiz, sekarang(), id).run();
    return { id, prefix, status: "siap", bilJadual: isi.length, bilBaris, saiz };
  } catch (e) {
    const mesej = String((e as Error)?.message ?? e).slice(0, 500);
    await buangPrefix(env.BACKUP, prefix).catch(() => 0);
    await db.prepare("UPDATE backup_log SET status = 'gagal', saiz = 0, mesej = ?, updated_at = ? WHERE id = ?")
      .bind(mesej, sekarang(), id).run();
    console.error("[jadual] backup:d1 gagal", mesej);
    return { id, prefix, status: "gagal", bilJadual: 0, bilBaris: 0, saiz: 0, mesej };
  }
}

/** Padam semua objek di bawah prefix; pulangkan bilangan. */
export async function buangPrefix(bucket: R2Bucket, prefix: string): Promise<number> {
  let n = 0;
  let cursor: string | undefined;
  do {
    const l = await bucket.list({ prefix, cursor });
    if (l.objects.length) await bucket.delete(l.objects.map((o) => o.key));
    n += l.objects.length;
    cursor = l.truncated ? l.cursor : undefined;
  } while (cursor);
  return n;
}

/** Cron 02:00 MYT: backup sekali sehari (tidak diulang jika sudah ada backup siap hari ini). */
export async function backupHarian(env: Env): Promise<RingkasanBackup | null> {
  const { tarikh } = capMasa(kiniMs());
  const ada = await env.DB.prepare("SELECT 1 FROM backup_log WHERE tarikh = ? AND status = 'siap' AND user_id IS NULL")
    .bind(tarikh).first();
  return ada ? null : backupD1(env, null);
}

/** Cron 03:00 MYT: buang backup melebihi tempoh simpanan (lifecycle bucket juga 30 hari). */
export async function bersihBackup(env: Env): Promise<number> {
  const had = new Date(kiniMs() - BACKUP.simpanHari * 86400000).toISOString();
  const lama = (await env.DB.prepare(
    "SELECT id, prefix FROM backup_log WHERE status IN ('siap','gagal','diproses') AND created_at < ?",
  ).bind(had).all<{ id: number; prefix: string }>()).results;
  for (const b of lama) {
    await buangPrefix(env.BACKUP, b.prefix);
    await env.DB.prepare("UPDATE backup_log SET status = 'dibuang', saiz = 0, updated_at = ? WHERE id = ?").bind(sekarang(), b.id).run();
  }
  return lama.length;
}
