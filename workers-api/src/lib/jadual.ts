import { kini, sekarang } from "./asas";
import { auditStmt } from "./audit";
import { PILIH_EVENT, type BarisEvent } from "./event";
import { bezaHari, hariMyt, mulaHariMyt, tambahHari } from "./masa";
import { laporanTertunggak, peringatanEvent, pinjamanLewat, sekali, type Penerima } from "./notifikasi";
import { muatBaris, tertunggak } from "./pinjaman";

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

/**
 * Pinjaman Lewat: pemohon & Pengurus Stor (aktif, cawangan sama) dimaklumkan hari pertama lewat,
 * kemudian setiap `pinjamanLewatSelangHari`. Kunci `sekali` menghalang pendua walaupun dijalankan setiap jam.
 */
export async function pinjamanLewatHarian(env: Env): Promise<number> {
  const db = env.DB;
  const hariIni = hariMyt(kini());
  const selang = Math.max(1, TETAPAN.pinjamanLewatSelangHari);
  const rows = (await db.prepare(
    `SELECT p.id, p.kod, p.cawangan_id, p.pemohon_id, p.tarikh_pulang, u.name AS u_name, u.status AS u_status
     FROM pinjaman p JOIN users u ON u.id = p.pemohon_id WHERE p.status = 'lewat'`,
  ).all<{ id: string; kod: string; cawangan_id: string; pemohon_id: string; tarikh_pulang: string; u_name: string; u_status: string }>()).results;
  if (!rows.length) return 0;
  const baris = await muatBaris(db, rows.map((p) => p.id));
  const stor = new Map<string, Penerima[]>();
  let n = 0;
  for (const p of rows) {
    const hari = bezaHari(p.tarikh_pulang, hariIni);
    if (hari < 1) continue;
    const baldi = Math.floor((hari - 1) / selang);
    const barang = (baris.get(p.id) ?? []).filter(tertunggak).map((b) => b.i_nama);
    const info = { id: p.id, kod: p.kod, pemohon: p.u_name, tarikh_pulang: p.tarikh_pulang };
    n += Number(await sekali(db, `pinjaman-lewat:${p.id}:${baldi}`, { id: p.pemohon_id, status: p.u_status },
      pinjamanLewat(fe(env), info, barang, hari, false)));
    if (!stor.has(p.cawangan_id)) {
      stor.set(p.cawangan_id, (await db.prepare(
        `SELECT u.id, u.status FROM users u WHERE u.status = 'aktif' AND COALESCE(u.cawangan_id, ?) = ?
           AND EXISTS (SELECT 1 FROM user_roles r WHERE r.user_id = u.id AND r.role = 'pengurus_stor')`,
      ).bind(env.DEFAULT_CAWANGAN_ID ?? "cpf-pahang", p.cawangan_id).all<{ id: string; status: string }>()).results);
    }
    for (const u of stor.get(p.cawangan_id)!) {
      if (u && u.id !== p.pemohon_id) {
        n += Number(await sekali(db, `pinjaman-lewat-stor:${p.id}:${baldi}`, u, pinjamanLewat(fe(env), info, barang, hari, true)));
      }
    }
  }
  return n;
}

/**
 * `pinjaman:semak-lewat` (setiap jam): pinjaman Dikeluarkan yang melepasi tarikh pulang → Lewat,
 * kemudian maklumkan pemohon & Pengurus Stor.
 */
export async function semakLewat(env: Env) {
  const db = env.DB;
  const lewat = (await db.prepare("SELECT id, kod, tarikh_pulang FROM pinjaman WHERE status = 'dikeluarkan' AND tarikh_pulang < ?")
    .bind(hariMyt(kini())).all<{ id: string; kod: string; tarikh_pulang: string }>()).results;
  if (lewat.length) {
    const masa = sekarang();
    await db.batch(lewat.flatMap((p) => [
      db.prepare("UPDATE pinjaman SET status = 'lewat', lewat_pada = ?, updated_at = ? WHERE id = ? AND status = 'dikeluarkan'")
        .bind(masa, masa, p.id),
      auditStmt(db, null, "pinjaman.lewat", "pinjaman", p.id, { kod: p.kod, tarikhPulang: p.tarikh_pulang }),
    ]));
  }
  return { ditanda: lewat.length, notifikasi: await pinjamanLewatHarian(env) };
}

/** Notifikasi harian 08:00 MYT. */
export async function notifikasiHarian(env: Env) {
  return {
    peringatan: await peringatanEventHarian(env),
    laporan: await laporanTertunggakHarian(env),
    pinjaman: await pinjamanLewatHarian(env),
  };
}
