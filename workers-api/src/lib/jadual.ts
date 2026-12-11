import { kini } from "./asas";
import { PILIH_EVENT, type BarisEvent } from "./event";
import { bezaHari, hariMyt, mulaHariMyt, tambahHari } from "./masa";
import { laporanTertunggak, peringatanEvent, sekali } from "./notifikasi";

/** Tetapan notifikasi berjadual (setara config/notifikasi.php). */
export const TETAPAN = { peringatanEventHari: [3, 1], laporanSelangHari: 7, pinjamanLewatSelangHari: 3 };

const fe = (env: Env) => String(env.FRONTEND_URL).replace(/\/$/, "");
const ringkas = (e: BarisEvent) => ({ ...e, lokasi_nama: e.l_nama, daerah_nama: e.d_nama });

/** Peringatan H-3 & H-1 kepada PIC + pegawai bertugas bagi event diluluskan. */
export async function peringatanEventHarian(env: Env): Promise<number> {
  const db = env.DB;
  const hariIni = hariMyt(kini());
  let n = 0;
  for (const h of TETAPAN.peringatanEventHari) {
    const mula = mulaHariMyt(tambahHari(hariIni, h));
    const akhir = new Date(mula.getTime() + 86400000 - 1);
    const evs = (await db.prepare(`${PILIH_EVENT} WHERE e.status = 'diluluskan' AND e.mula BETWEEN ? AND ?`)
      .bind(mula.toISOString(), akhir.toISOString()).all<BarisEvent>()).results;
    for (const e of evs) {
      const orang = (await db.prepare(
        `SELECT u.id, u.status FROM users u WHERE u.id = ? OR u.id IN (SELECT user_id FROM event_pegawai WHERE event_id = ?)`,
      ).bind(e.pic_id, e.id).all<{ id: string; status: string }>()).results;
      for (const u of orang) n += Number(await sekali(db, `event-ingat:${e.id}:${h}`, u, peringatanEvent(fe(env), ringkas(e), h)));
    }
  }
  return n;
}

/** Laporan belum dihantar: PIC dimaklumkan hari pertama selepas tamat, kemudian setiap `laporanSelangHari`. */
export async function laporanTertunggakHarian(env: Env): Promise<number> {
  const db = env.DB;
  const hariIni = hariMyt(kini());
  const selang = Math.max(1, TETAPAN.laporanSelangHari);
  const evs = (await db.prepare(`${PILIH_EVENT} WHERE e.status = 'diluluskan' AND e.tamat < ?`)
    .bind(mulaHariMyt(hariIni).toISOString()).all<BarisEvent>()).results;
  let n = 0;
  for (const e of evs) {
    const hari = bezaHari(hariMyt(e.tamat), hariIni);
    if (hari < 1 || !e.pic_status) continue;
    const baldi = Math.floor((hari - 1) / selang);
    n += Number(await sekali(db, `laporan-lewat:${e.id}:${baldi}`, { id: e.pic_id, status: e.pic_status },
      laporanTertunggak(fe(env), ringkas(e), hari)));
  }
  return n;
}

/** Notifikasi harian 08:00 MYT. (Pinjaman lewat ditambah dalam Fasa D.) */
export async function notifikasiHarian(env: Env) {
  return { peringatan: await peringatanEventHarian(env), laporan: await laporanTertunggakHarian(env) };
}
