import { mulaHariMyt, tambahHari } from "./masa";
import { baris as barisSku, bulanan, pegawaiCawangan, sasaran, senaraiPetunjuk } from "./sku";
import type { Xlsx } from "./xlsx";

/**
 * Statistik cawangan bagi julat tarikh (waktu Malaysia, termasuk kedua-dua hujung) — setara App\Services\Statistik.
 * Satu sumber untuk paparan dan eksport supaya angka sentiasa sepadan.
 */

const TOP = 10;
export const JENIS_BAHAN_LABEL: Record<string, string> = { poster: "Poster", gambar: "Gambar", video: "Video", dokumen: "Dokumen" };

/** Senarai YYYY-MM bagi setiap bulan dalam julat. */
export function senaraiBulan(dari: string, hingga: string) {
  const out: string[] = [];
  let [y, m] = dari.split("-").map(Number) as [number, number];
  const [ya, ma] = hingga.split("-").map(Number) as [number, number];
  while (y < ya || (y === ya && m <= ma)) {
    out.push(`${y}-${String(m).padStart(2, "0")}`);
    if (++m > 12) { m = 1; y++; }
  }
  return out;
}

type NamaN = { nama: string; n: number; peserta: number };

export async function statistik(db: D1Database, cawangan: string, dari: string, hingga: string, kiniIso: string) {
  const mula = mulaHariMyt(dari).toISOString();
  const tamat = mulaHariMyt(tambahHari(hingga, 1)).toISOString();
  const selesai = "FROM events e LEFT JOIN event_laporan l ON l.event_id = e.id WHERE e.cawangan_id = ?1 AND e.status = 'selesai' AND e.mula >= ?2 AND e.mula < ?3";
  const bahanLulus = "FROM bahan b WHERE b.cawangan_id = ?1 AND b.status = 'diluluskan' AND b.deleted_at IS NULL AND b.tarikh BETWEEN ?4 AND ?5";
  const muatTurun = `FROM bahan_akses a JOIN bahan b ON b.id = a.bahan_id
    WHERE b.cawangan_id = ?1 AND a.jenis IN ('muat_turun','zip') AND a.created_at >= ?2 AND a.created_at < ?3`;
  const pinjaman = "FROM pinjaman p WHERE p.cawangan_id = ?1 AND p.dikeluarkan_pada IS NOT NULL AND p.dikeluarkan_pada >= ?2 AND p.dikeluarkan_pada < ?3";
  // D1 mewajibkan bilangan bind = nombor parameter tertinggi yang digunakan.
  const param = [cawangan, mula, tamat, dari, hingga, kiniIso];
  const q = (sql: string) => db.prepare(sql).bind(...param.slice(0, Math.max(...[...sql.matchAll(/\?(\d)/g)].map((m) => Number(m[1])))));

  const r = await db.batch<Record<string, unknown>>([
    q(`SELECT
        (SELECT COUNT(*) ${selesai}) AS eventSelesai,
        (SELECT COUNT(*) FROM events WHERE cawangan_id = ?1 AND status = 'diluluskan' AND mula >= ?2 AND mula < ?3 AND tamat <= ?6) AS eventBelumLapor,
        (SELECT COALESCE(SUM(l.peserta_sebenar), 0) ${selesai}) AS peserta,
        (SELECT COUNT(*) ${bahanLulus}) AS bahanDiluluskan,
        (SELECT COUNT(*) ${muatTurun}) AS muatTurun,
        (SELECT COUNT(*) ${pinjaman}) AS pinjaman`),
    q(`SELECT j.nama AS nama, COUNT(*) AS n, COALESCE(SUM(l.peserta_sebenar), 0) AS peserta
       FROM events e LEFT JOIN event_laporan l ON l.event_id = e.id JOIN jenis_event j ON j.id = e.jenis_event_id
       WHERE e.cawangan_id = ?1 AND e.status = 'selesai' AND e.mula >= ?2 AND e.mula < ?3 GROUP BY j.nama ORDER BY n DESC, j.nama`),
    q(`SELECT d.nama AS nama, COUNT(*) AS n, COALESCE(SUM(l.peserta_sebenar), 0) AS peserta
       FROM events e LEFT JOIN event_laporan l ON l.event_id = e.id JOIN daerah d ON d.id = e.daerah_id
       WHERE e.cawangan_id = ?1 AND e.status = 'selesai' AND e.mula >= ?2 AND e.mula < ?3 GROUP BY d.nama ORDER BY n DESC, d.nama`),
    q(`SELECT strftime('%Y-%m', e.mula, '+8 hours') AS bulan, COUNT(*) AS n, COALESCE(SUM(l.peserta_sebenar), 0) AS peserta ${selesai} GROUP BY 1`),
    q(`SELECT b.jenis AS nama, COUNT(*) AS n ${bahanLulus} GROUP BY b.jenis ORDER BY n DESC, b.jenis`),
    q(`SELECT b.id AS id, b.tajuk AS nama, b.jenis AS jenis, COUNT(*) AS n ${muatTurun} AND b.deleted_at IS NULL
       GROUP BY b.id, b.tajuk, b.jenis ORDER BY n DESC, b.tajuk LIMIT ${TOP}`),
    q(`SELECT i.id AS id, i.kod AS kod, i.nama AS nama, COUNT(DISTINCT p.id) AS n,
         COALESCE(SUM(pi.kuantiti_keluar + COALESCE(pu.c, 0)), 0) AS kuantiti
       ${pinjaman.replace("FROM pinjaman p", `FROM pinjaman p JOIN pinjaman_item pi ON pi.pinjaman_id = p.id
         JOIN inventori_item i ON i.id = pi.item_id
         LEFT JOIN (SELECT pinjaman_item_id, COUNT(*) AS c FROM pinjaman_unit GROUP BY pinjaman_item_id) pu ON pu.pinjaman_item_id = pi.id`)}
       GROUP BY i.id, i.kod, i.nama ORDER BY n DESC, i.nama LIMIT ${TOP}`),
  ]);
  const [ring, jenis, daerah, bulan, bahanJenis, bahanPop, invPop] = r.map((x) => x.results);
  const int = (v: unknown) => Number(v ?? 0);
  const ikutBulan = new Map(bulan!.map((b) => [String(b.bulan), b]));
  const namaN = (x: Record<string, unknown>): NamaN => ({ nama: String(x.nama), n: int(x.n), peserta: int(x.peserta) });
  const s = ring![0]!;
  return {
    julat: { dari, hingga },
    ringkasan: {
      eventSelesai: int(s.eventSelesai),
      eventBelumLapor: int(s.eventBelumLapor),
      peserta: int(s.peserta),
      bahanDiluluskan: int(s.bahanDiluluskan),
      muatTurun: int(s.muatTurun),
      pinjaman: int(s.pinjaman),
    },
    eventIkutJenis: jenis!.map(namaN),
    eventIkutDaerah: daerah!.map(namaN),
    eventIkutBulan: senaraiBulan(dari, hingga).map((b) => ({ bulan: b, n: int(ikutBulan.get(b)?.n), peserta: int(ikutBulan.get(b)?.peserta) })),
    bahanIkutJenis: bahanJenis!.map((x) => ({ nama: String(x.nama), n: int(x.n) })),
    bahanPopular: bahanPop!.map((x) => ({ id: String(x.id), nama: String(x.nama), jenis: String(x.jenis), n: int(x.n) })),
    inventoriPopular: invPop!.map((x) => ({ id: String(x.id), kod: String(x.kod), nama: String(x.nama), n: int(x.n), kuantiti: int(x.kuantiti) })),
  };
}

/** Helaian "SKU {tahun}": pencapaian, sasaran & % setiap petunjuk bagi semua pegawai aktif. */
export async function helaianSku(xlsx: Xlsx, db: D1Database, cawangan: string, tahun: number) {
  const [petunjuk, pegawai] = await Promise.all([senaraiPetunjuk(db, cawangan), pegawaiCawangan(db, cawangan)]);
  const [b, s] = await Promise.all([
    bulanan(db, cawangan, tahun, petunjuk, pegawai.map((u) => u.id)),
    sasaran(db, petunjuk.map((p) => p.id), tahun),
  ]);
  const tajuk: string[] = ["Pegawai", "Jawatan"];
  for (const p of petunjuk) tajuk.push(`${p.kod} ${p.nama}`, `${p.kod} sasaran`, `${p.kod} %`);
  const rows: (string | number | null)[][] = [tajuk];
  for (const u of pegawai) {
    const row: (string | number | null)[] = [u.name, u.jawatan];
    for (const n of barisSku(petunjuk, b, s, u.id)) row.push(n.pencapaian, n.sasaran, n.peratus);
    rows.push(row);
  }
  xlsx.tambah(`SKU ${tahun}`, rows);
}
