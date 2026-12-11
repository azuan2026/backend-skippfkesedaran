import { sekarang } from "./asas";
import { hari, julat, tarikh } from "./masa";

/**
 * Notifikasi (setara App\Notifications). Pelan Workers Free tiada e-mel keluar, jadi mesej disimpan dalam
 * `notifikasi_keluar` (setara pemacu emel `log` yang digunakan sekarang) — sedia untuk dihantar kemudian.
 */
export type Mesej = { jenis: string; subjek: string; baris: string[]; url: string | null; data?: Record<string, unknown> };

export type Penerima = { id: string; status: string } | null | undefined;

const SUBJEK = (s: string) => `[Bahan Kesedaran CPF] ${s}`;

function simpan(db: D1Database, userId: string, m: Mesej) {
  return db
    .prepare("INSERT INTO notifikasi_keluar (user_id, jenis, subjek, baris, url, data, created_at) VALUES (?,?,?,?,?,?,?)")
    .bind(userId, m.jenis, SUBJEK(m.subjek), JSON.stringify(m.baris), m.url, m.data ? JSON.stringify(m.data) : null, sekarang());
}

/** Hantar kepada pengguna aktif, tidak termasuk pelaku tindakan dan tanpa pendua. */
export async function kepada(db: D1Database, penerima: Penerima[], m: Mesej, kecualiId: string | null = null): Promise<number> {
  const dilihat = new Set<string>();
  const stmts: D1PreparedStatement[] = [];
  for (const u of penerima) {
    if (!u || u.id === kecualiId || dilihat.has(u.id) || u.status !== "aktif") continue;
    dilihat.add(u.id);
    stmts.push(simpan(db, u.id, m));
  }
  if (stmts.length) await db.batch(stmts);
  return stmts.length;
}

/** Hantar sekali sahaja bagi kunci ini (notifikasi berjadual). */
export async function sekali(db: D1Database, kunci: string, u: Penerima, m: Mesej): Promise<boolean> {
  if (!u || u.status !== "aktif") return false;
  const r = await db
    .prepare("INSERT OR IGNORE INTO notifikasi_log (kunci, user_id, jenis, created_at) VALUES (?,?,?,?)")
    .bind(`${kunci}:${u.id}`.slice(0, 191), u.id, m.jenis, sekarang())
    .run();
  if (!r.meta.changes) return false;
  await simpan(db, u.id, m).run();
  return true;
}

// ── Templat mesej (BM) ─────────────────────────────────────────────────────────

export type EventRingkas = {
  id: string; nama: string; mula: string; tamat: string; status: string;
  tempat: string | null; lokasi_nama?: string | null; daerah_nama?: string | null; pic_name?: string | null;
};

const tempatTeks = (e: EventRingkas) => (e.lokasi_nama ?? e.tempat ?? "-") + (e.daerah_nama ? `, ${e.daerah_nama}` : "");
const huruf1 = (s: string) => s.charAt(0).toUpperCase() + s.slice(1);

export function tugasanEvent(frontend: string, e: EventRingkas, pic: boolean): Mesej {
  return {
    jenis: "TugasanEvent",
    subjek: (pic ? "Anda PIC: " : "Tugasan event: ") + e.nama,
    baris: [
      pic
        ? "Anda telah dilantik sebagai **PIC (Person In Charge)** bagi event berikut:"
        : "Anda telah ditugaskan sebagai pegawai bertugas bagi event berikut:",
      `**${e.nama}**`,
      `Tarikh: ${julat(e.mula, e.tamat)}`,
      `Tempat: ${tempatTeks(e)}`,
      `Status: ${huruf1(e.status)}`,
      ...(pic ? ["Sebagai PIC, anda perlu menghantar laporan selepas event tamat."] : []),
    ],
    url: `${frontend}/event/${e.id}`,
    data: { eventId: e.id, pic },
  };
}

const LABEL: Record<string, string> = { event: "Cadangan event", bahan: "Bahan", pinjaman: "Permohonan pinjaman" };

export function keputusanSemakan(
  frontend: string, jenis: string, tajuk: string, lulus: boolean, sebab: string | null, path: string, penyemak: string | null,
): Mesej {
  const label = LABEL[jenis] ?? huruf1(jenis);
  const baris = [`${label} anda **${tajuk}** telah **${lulus ? "DILULUSKAN" : "DITOLAK"}**${penyemak ? ` oleh ${penyemak}.` : "."}`];
  if (!lulus) baris.push(`Sebab: ${sebab ?? "-"}`, "Anda boleh menyunting dan menghantar semula.");
  else if (jenis === "pinjaman") baris.push("Sila berhubung dengan Pengurus Stor untuk mengambil barang pada tarikh ambil.");
  return {
    jenis: "KeputusanSemakan",
    subjek: `${label} ${tajuk}: ${lulus ? "diluluskan" : "ditolak"}`,
    baris,
    url: frontend + path,
    data: { jenis, lulus, sebab },
  };
}

export function peringatanEvent(frontend: string, e: EventRingkas, hari: number): Mesej {
  const bila = hari === 1 ? "esok" : `dalam ${hari} hari`;
  return {
    jenis: "PeringatanEvent",
    subjek: `Peringatan: ${e.nama} ${bila}`,
    baris: [
      `Event berikut akan bermula **${bila}**:`,
      `**${e.nama}**`,
      `Tarikh: ${julat(e.mula, e.tamat)}`,
      `Tempat: ${tempatTeks(e)}`,
      `PIC: ${e.pic_name ?? "-"}`,
      "Pastikan bahan, barang pinjaman stor dan pegawai bertugas telah sedia.",
    ],
    url: `${frontend}/event/${e.id}`,
    data: { eventId: e.id, hari },
  };
}

export function laporanTertunggak(frontend: string, e: EventRingkas, hari: number): Mesej {
  return {
    jenis: "LaporanTertunggak",
    subjek: `Laporan belum dihantar: ${e.nama}`,
    baris: [
      `Event **${e.nama}** telah tamat pada ${tarikh(e.tamat)} (${hari} hari lalu), tetapi laporan event belum dihantar.`,
      "Sila hantar laporan (bilangan peserta sebenar, ringkasan dan isu) supaya event dapat ditutup dan dikira dalam KPI.",
    ],
    url: `${frontend}/event/${e.id}`,
    data: { eventId: e.id, hari },
  };
}


/** Pinjaman melepasi tarikh pulang (kepada pemohon & Pengurus Stor). */
export function pinjamanLewat(
  frontend: string, p: { id: string; kod: string; pemohon: string; tarikh_pulang: string }, barang: string[], hariLewat: number, untukStor: boolean,
): Mesej {
  return {
    jenis: "PinjamanLewat",
    subjek: `Pinjaman ${p.kod} lewat ${hariLewat} hari`,
    baris: [
      untukStor
        ? `Pinjaman **${p.kod}** oleh ${p.pemohon} belum dipulangkan sepenuhnya.`
        : `Pinjaman anda **${p.kod}** belum dipulangkan sepenuhnya.`,
      `Tarikh pulang: ${hari(p.tarikh_pulang)} (lewat ${hariLewat} hari)`,
      "Barang belum dipulangkan:",
      ...(barang.length ? barang.map((n) => `• ${n}`) : ["-"]),
      untukStor ? "Sila hubungi pemohon untuk susulan." : "Sila pulangkan barang kepada Pengurus Stor secepat mungkin.",
    ],
    url: `${frontend}/pinjaman/${p.id}`,
    data: { pinjamanId: p.id, hari: hariLewat, untukStor },
  };
}
