import { env } from "cloudflare:workers";
import { beforeEach, expect, it } from "vitest";
import { tetapMasa } from "../src/lib/asas";
import { BACKUP, backupD1, bersihBackup } from "../src/lib/backup";
import { jalankanJadual } from "../src/lib/cron";
import { janaPulih, nilaiSql, sisipan, type FailJadual, type Manifest } from "../src/lib/pulih";
import { ringkasanStoran } from "../src/lib/storan";
import { Klien, buatEvent, buatPengguna, kiraAudit } from "./bantu";

const db = () => env.DB;

async function semuaJadual() {
  const r = await db().prepare(
    "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name NOT LIKE '_cf_%' ORDER BY name",
  ).all<{ name: string }>();
  return r.results.map((t) => t.name);
}

/** Kandungan setiap jadual (kecuali sesi) untuk perbandingan sebelum/selepas pulih. */
async function syot() {
  const out: Record<string, unknown[]> = {};
  for (const t of await semuaJadual()) {
    if (BACKUP.dikecualikan.includes(t)) continue;
    out[t] = (await db().prepare(`SELECT * FROM "${t}" ORDER BY rowid`).all()).results;
  }
  return out;
}

async function bacaBackup(prefix: string) {
  const m = (await (await env.BACKUP.get(prefix + "manifest.json"))!.json()) as Manifest;
  const fail: Record<string, FailJadual> = {};
  for (const j of m.jadual) fail[j.nama] = (await (await env.BACKUP.get(prefix + j.fail))!.json()) as FailJadual;
  return { m, fail };
}

async function kosongkanDb() {
  const r = await db().prepare(
    "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name NOT LIKE '_cf_%' ORDER BY rowid DESC",
  ).all<{ name: string }>();
  await db().batch([
    db().prepare("PRAGMA defer_foreign_keys = on"),
    ...r.results.map((t) => db().prepare(`DROP TABLE IF EXISTS "${t.name}"`)),
  ]);
}

let bos: Klien;
let bosId: string;

beforeEach(async () => {
  tetapMasa("2026-12-12T18:00:00Z"); // 02:00 MYT 13 Dis
  bosId = (await buatPengguna({ email: "boss@moh.gov.my", name: "Bos", roles: ["superadmin", "pegawai"] })).id;
  bos = await new Klien().sebagai("boss@moh.gov.my");
});

it("latihan pulih: backup → DB dikosongkan → pulih → data, indeks & pencetus sama", async () => {
  const ali = await buatPengguna({ email: "ali@moh.gov.my", name: "Ali bin Abu 'Pak Li' — 😀", roles: ["pegawai"] });
  const ev = await buatEvent({ nama: `Pameran "Ubat" O'Reilly\nbaris 2`, pic_id: ali.id, dicipta_oleh: ali.id });
  // > 2 pusingan untuk audit_logs (500 baris sepusingan) — termasuk data JSON & NULL.
  const stmts = Array.from({ length: 1234 }, (_, i) =>
    db().prepare("INSERT INTO audit_logs (user_id, tindakan, entiti, entiti_id, data, ip, created_at) VALUES (?,?,?,?,?,?,?)")
      .bind(i % 2 ? ali.id : null, "ujian.pulih", "event", ev, JSON.stringify({ i, teks: "a'b\"c" }), null, "2026-12-12T00:00:00+00:00"));
  for (let i = 0; i < stmts.length; i += 100) await db().batch(stmts.slice(i, i + 100));

  const sebelum = await syot();
  const indeksSebelum = await db().prepare("SELECT type, name, sql FROM sqlite_master WHERE type IN ('index','trigger') AND sql IS NOT NULL ORDER BY name").all();

  const r = await backupD1(env, null);
  expect(r.status).toBe("siap");
  expect(r.prefix).toBe("d1/2026-12-13T0200/");
  expect(r.bilBaris).toBe(Object.values(sebelum).reduce((a, b) => a + b.length, 0) + 1); // + baris backup_log sendiri
  const { m, fail } = await bacaBackup(r.prefix);
  expect(m.jadual.find((j) => j.nama === "sessions")?.baris).toBe(0); // skema sahaja
  expect(fail.sessions!.baris).toEqual([]);
  expect(m.jadual.map((j) => j.nama)).toContain("d1_migrations");
  expect(fail.audit_logs!.baris.length).toBe(sebelum.audit_logs!.length);

  // Latihan pulih ke DB kosong.
  await kosongkanDb();
  expect(await semuaJadual()).toEqual([]);
  const sql = janaPulih(m, fail);
  await db().batch(sql.map((s) => db().prepare(s)));

  const selepas = await syot();
  // backup_log dicipta semasa backup (status 'diproses' dalam syot backup) — selebihnya mesti sama tepat.
  delete (sebelum as any).backup_log;
  delete (selepas as any).backup_log;
  expect(selepas).toEqual(sebelum);
  const indeksSelepas = await db().prepare("SELECT type, name, sql FROM sqlite_master WHERE type IN ('index','trigger') AND sql IS NOT NULL ORDER BY name").all();
  expect(indeksSelepas.results).toEqual(indeksSebelum.results);
  // Pencetus append-only kembali aktif.
  await expect(db().prepare("DELETE FROM audit_logs").run()).rejects.toThrow();
  // Aplikasi berfungsi selepas pulih: AUTOINCREMENT diteruskan, login berjalan.
  await bos.sebagai("boss@moh.gov.my");
  const ev2 = await bos.get("/api/me");
  expect(ev2.status).toBe(200);
});

it("cron 02:00 MYT menjalankan backup sekali sehari; 03:00 buang backup > 30 hari", async () => {
  await jalankanJadual(env, new Date("2026-12-12T18:00:00Z"));
  await jalankanJadual(env, new Date("2026-12-12T18:00:00Z")); // ulang (cth. cron dicuba semula) — tiada pendua
  const log = (await db().prepare("SELECT * FROM backup_log").all<{ status: string; prefix: string; saiz: number }>()).results;
  expect(log).toHaveLength(1);
  expect(log[0]!.status).toBe("siap");
  expect(log[0]!.saiz).toBeGreaterThan(0);
  expect((await env.BACKUP.list({ prefix: log[0]!.prefix })).objects.length).toBeGreaterThan(10);
  // Saiz backup dikira dalam kuota storan akaun.
  expect((await ringkasanStoran(env)).guna).toBe(log[0]!.saiz);

  // Jam lain: tiada backup.
  await jalankanJadual(env, new Date("2026-12-12T20:00:00Z"));
  expect((await db().prepare("SELECT COUNT(*) n FROM backup_log").first<{ n: number }>())!.n).toBe(1);

  // 31 hari kemudian, 03:00 MYT: dibuang.
  tetapMasa("2027-01-12T19:00:00Z");
  await jalankanJadual(env, new Date("2027-01-12T19:00:00Z"));
  const l2 = (await db().prepare("SELECT status, saiz FROM backup_log").all<{ status: string; saiz: number }>()).results;
  expect(l2[0]).toEqual({ status: "dibuang", saiz: 0 });
  expect((await env.BACKUP.list({ prefix: log[0]!.prefix })).objects).toHaveLength(0);
  expect(await bersihBackup(env)).toBe(0);
});

it("backup gagal: objek separa dibuang & status gagal", async () => {
  const asal = env.BACKUP.put.bind(env.BACKUP);
  let n = 0;
  const bucket = {
    put: (k: string, v: any, o: any) => (++n === 3 ? Promise.reject(new Error("R2 penuh")) : asal(k, v, o)),
    list: env.BACKUP.list.bind(env.BACKUP),
    delete: env.BACKUP.delete.bind(env.BACKUP),
  } as unknown as R2Bucket;
  const r = await backupD1({ ...env, BACKUP: bucket }, null);
  expect(r.status).toBe("gagal");
  expect(r.mesej).toContain("R2 penuh");
  expect((await env.BACKUP.list({ prefix: r.prefix })).objects).toHaveLength(0);
  expect((await db().prepare("SELECT status FROM backup_log WHERE id = ?").bind(r.id).first<{ status: string }>())!.status).toBe("gagal");
});

it("/api/admin/backup: superadmin sahaja; jalankan & senarai", async () => {
  await buatPengguna({ email: "ali@moh.gov.my", roles: ["pegawai", "penyelaras"] });
  const ali = await new Klien().sebagai("ali@moh.gov.my");
  expect((await ali.get("/api/admin/backup")).status).toBe(403);
  expect((await ali.post("/api/admin/backup")).status).toBe(403);

  const r = await bos.post("/api/admin/backup");
  expect(r.status).toBe(201);
  expect(r.body.data).toMatchObject({ status: "siap", prefix: "d1/2026-12-13T0200/" });
  expect(await kiraAudit("backup.d1")).toBe(1);
  const l = await bos.get("/api/admin/backup");
  expect(l.body.data[0]).toMatchObject({ status: "siap", userId: bosId, bilJadual: expect.any(Number) });

  // Backup manual tidak menghalang backup cron hari yang sama.
  await jalankanJadual(env, new Date("2026-12-12T18:00:00Z"));
  expect((await db().prepare("SELECT COUNT(*) n FROM backup_log WHERE status = 'siap'").first<{ n: number }>())!.n).toBe(2);
});

it("penjana SQL: petikan, nombor, NULL & pecahan pernyataan besar", () => {
  expect(nilaiSql("O'Reilly")).toBe("'O''Reilly'");
  expect(nilaiSql(null)).toBe("NULL");
  expect(nilaiSql(1.5)).toBe("1.5");
  expect(() => nilaiSql({})).toThrow();
  const besar = sisipan({ jadual: "t", lajur: ["a"], baris: Array.from({ length: 3000 }, () => ["x".repeat(100)]) });
  expect(besar.length).toBeGreaterThan(1);
  for (const s of besar) expect(s.length).toBeLessThan(100_000);
  expect(() => janaPulih({ versi: 1, tarikh: "", dicipta: "", appEnv: "", skemaLain: [],
    jadual: [{ nama: "t", sql: "CREATE TABLE t (a)", lajur: ["a"], baris: 2, fail: "t.json" }] },
  { t: { jadual: "t", lajur: ["a"], baris: [[1]] } })).toThrow(/manifest/);
});
