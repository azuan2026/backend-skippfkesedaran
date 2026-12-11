import { Hono } from "hono";
import { sekarang } from "../lib/asas";
import { PILIH_BAHAN, bahanKeApi, type BarisBahan } from "../lib/bahan";
import { PILIH_EVENT, cawanganDari, eventKeApi, penyelaras, type BarisEvent } from "../lib/event";
import type { AppEnv } from "../lib/jenis";
import { MYT_MS } from "../lib/masa";
import { penggunaWajib, wajibLogin } from "../lib/sesi";

const HAD = 5;

/** Isnin 00:00 – Ahad 23:59:59.999 (waktu Malaysia) bagi minggu semasa, sebagai ISO UTC. */
function mingguIni(kiniIso: string): [string, string] {
  const l = new Date(Date.parse(kiniIso) + MYT_MS);
  const hariIni = Date.UTC(l.getUTCFullYear(), l.getUTCMonth(), l.getUTCDate());
  const isnin = hariIni - ((l.getUTCDay() + 6) % 7) * 86400000;
  return [new Date(isnin - MYT_MS).toISOString(), new Date(isnin + 7 * 86400000 - 1 - MYT_MS).toISOString()];
}

/**
 * Dashboard: semua pegawai — event akan datang saya, tugasan tertunggak, bahan terbaru;
 * penyelaras/superadmin — + menunggu kelulusan, event minggu ini, laporan lewat.
 */
export const laluanDashboard = new Hono<AppEnv>().get("/", wajibLogin(), async (c) => {
  const me = penggunaWajib(c);
  const db = c.env.DB;
  const caw = cawanganDari(me, c.env);
  const kini = sekarang();
  const ev = (where: string, order: string, had: number, ...nilai: unknown[]) =>
    db.prepare(`${PILIH_EVENT} WHERE e.cawangan_id = ? AND ${where} ORDER BY ${order} LIMIT ${had}`).bind(caw, ...nilai);
  const bh = (where: string, order: string, had: number, ...nilai: unknown[]) =>
    db.prepare(`${PILIH_BAHAN} WHERE b.cawangan_id = ? AND b.deleted_at IS NULL AND ${where} ORDER BY ${order} LIMIT ${had}`).bind(caw, ...nilai);
  const libat = "(e.pic_id = ? OR e.dicipta_oleh = ? OR EXISTS (SELECT 1 FROM event_pegawai ep WHERE ep.event_id = e.id AND ep.user_id = ?))";

  const stmts = [
    ev(`${libat} AND e.status IN ('cadangan','diluluskan') AND e.tamat > ?`, "e.mula", HAD, me.id, me.id, me.id, kini),
    ev("e.pic_id = ? AND e.status = 'diluluskan' AND e.tamat <= ?", "e.tamat", 10, me.id, kini),
    ev("e.dicipta_oleh = ? AND e.status = 'ditolak'", "e.disemak_pada DESC", 10, me.id),
    bh("b.dimuat_naik_oleh = ? AND b.status = 'ditolak'", "b.disemak_pada DESC", 10, me.id),
    bh("b.dimuat_naik_oleh = ? AND b.status = 'draf'", "b.created_at DESC", 10, me.id),
    bh("b.status = 'diluluskan'", "b.disemak_pada DESC", 4),
  ];
  const lulus = penyelaras(me);
  if (lulus) {
    const [mula, akhir] = mingguIni(kini);
    stmts.push(
      db.prepare("SELECT COUNT(*) AS n FROM events WHERE cawangan_id = ? AND status = 'cadangan'").bind(caw),
      ev("e.status = 'cadangan'", "e.created_at", HAD),
      db.prepare("SELECT COUNT(*) AS n FROM bahan WHERE cawangan_id = ? AND status = 'menunggu' AND deleted_at IS NULL").bind(caw),
      bh("b.status = 'menunggu'", "b.dihantar_pada", HAD),
      db.prepare("SELECT COUNT(*) AS n FROM events WHERE cawangan_id = ? AND status = 'diluluskan' AND tamat <= ?").bind(caw, kini),
      ev("e.status = 'diluluskan' AND e.tamat <= ?", "e.tamat", HAD, kini),
      ev("e.status IN ('diluluskan','selesai') AND e.mula <= ? AND e.tamat >= ?", "e.mula", 20, akhir, mula),
    );
  }
  const r = await db.batch(stmts);
  const E = (i: number) => (r[i]!.results as BarisEvent[]).map(eventKeApi);
  const B = (i: number) => (r[i]!.results as BarisBahan[]).map(bahanKeApi);
  const N = (i: number) => (r[i]!.results[0] as { n: number }).n;
  const tugasE = (i: number, jenis: string) => E(i).map((event) => ({ jenis, event, bahan: null }));
  const tugasB = (i: number, jenis: string) => B(i).map((bahan) => ({ jenis, event: null, bahan }));

  return c.json({
    data: {
      eventAkanDatang: E(0),
      tugasan: [...tugasE(1, "laporan"), ...tugasE(2, "event_ditolak"), ...tugasB(3, "bahan_ditolak"), ...tugasB(4, "upload_tak_siap")],
      bahanTerbaru: B(5),
      penyelaras: lulus
        ? {
            eventMenunggu: { jumlah: N(6), senarai: E(7) },
            bahanMenunggu: { jumlah: N(8), senarai: B(9) },
            laporanLewat: { jumlah: N(10), senarai: E(11) },
            eventMingguIni: E(12),
          }
        : null,
    },
  });
});
