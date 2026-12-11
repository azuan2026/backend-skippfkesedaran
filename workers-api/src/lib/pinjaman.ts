import { penyelaras } from "./event";
import { bolehUrus, STATUS_KELUAR, urlGambar, type StatusPinjaman } from "./inventori";
import type { Pengguna } from "./jenis";
import { iso } from "./masa";

export const PILIH_PINJAMAN = `SELECT p.*, u.name AS u_name, u.email AS u_email, u.status AS u_status, e.nama AS e_nama,
  s.name AS s_name, s.email AS s_email, k.name AS k_name, k.email AS k_email,
  (SELECT json_group_array(json_object('nama', x.nama, 'kuantiti', x.kuantiti)) FROM
    (SELECT i.nama, pi.kuantiti FROM pinjaman_item pi JOIN inventori_item i ON i.id = pi.item_id
     WHERE pi.pinjaman_id = p.id ORDER BY pi.id) x) AS ringkasan_json
  FROM pinjaman p JOIN users u ON u.id = p.pemohon_id LEFT JOIN events e ON e.id = p.event_id
  LEFT JOIN users s ON s.id = p.disemak_oleh LEFT JOIN users k ON k.id = p.dikeluarkan_oleh`;

export type BarisPinjaman = {
  id: string; cawangan_id: string; kod: string; pemohon_id: string; event_id: string | null; tujuan: string | null;
  tarikh_ambil: string; tarikh_pulang: string; status: StatusPinjaman; sebab: string | null; catatan: string | null;
  disemak_oleh: string | null; disemak_pada: string | null; dikeluarkan_oleh: string | null; dikeluarkan_pada: string | null;
  dipulangkan_pada: string | null; lewat_pada: string | null; created_at: string;
  u_name: string; u_email: string; u_status: string; e_nama: string | null;
  s_name: string | null; s_email: string | null; k_name: string | null; k_email: string | null; ringkasan_json: string;
};

// ── Kebenaran (setara Pinjaman::can*) ───────────────────────────────────────

export const pelulus = penyelaras;
export const lihatSemua = (u: Pengguna) => pelulus(u) || bolehUrus(u);
type P = { pemohon_id: string; status: string };
export const bolehLihat = (p: P, u: Pengguna) => p.pemohon_id === u.id || lihatSemua(u);
export const bolehSunting = (p: P, u: Pengguna) => p.pemohon_id === u.id && ["dimohon", "ditolak"].includes(p.status);
export const bolehSemak = (p: P, u: Pengguna) => pelulus(u) && p.status === "dimohon";
export const bolehBatal = (p: P, u: Pengguna) =>
  (p.pemohon_id === u.id || pelulus(u)) && ["dimohon", "diluluskan"].includes(p.status);
export const bolehKeluar = (p: P, u: Pengguna) => bolehUrus(u) && p.status === "diluluskan";
export const bolehPulang = (p: P, u: Pengguna) => bolehUrus(u) && (STATUS_KELUAR as string[]).includes(p.status);

// ── Baris pinjaman ──────────────────────────────────────────────────────────

export type UnitPinjaman = {
  id: number; pinjaman_item_id: number; unit_id: string; keluar_pada: string; pulang_pada: string | null;
  keadaan_pulang: string | null; catatan: string | null; un_kod: string; un_status: string; un_item: string; un_catatan: string | null;
};
export type BarisItemPinjaman = {
  id: number; pinjaman_id: string; item_id: string; kuantiti: number; kuantiti_keluar: number; kuantiti_pulang: number;
  selesai: number; catatan_pulang: string | null;
  i_kod: string; i_nama: string; i_jenis: "berunit" | "pukal"; i_kuantiti: number; i_thumb: string | null;
  units: UnitPinjaman[];
};

/** Baris + unit bagi senarai pinjaman (satu batch). */
export async function muatBaris(db: D1Database, pinjamanIds: string[]): Promise<Map<string, BarisItemPinjaman[]>> {
  const out = new Map<string, BarisItemPinjaman[]>();
  if (!pinjamanIds.length) return out;
  const ids = JSON.stringify(pinjamanIds);
  const [rb, ru] = await db.batch([
    db.prepare(`SELECT pi.*, i.kod AS i_kod, i.nama AS i_nama, i.jenis AS i_jenis, i.kuantiti AS i_kuantiti, i.thumbnail_key AS i_thumb
      FROM pinjaman_item pi JOIN inventori_item i ON i.id = pi.item_id
      WHERE pi.pinjaman_id IN (SELECT value FROM json_each(?)) ORDER BY pi.id`).bind(ids),
    db.prepare(`SELECT pu.*, un.kod AS un_kod, un.status AS un_status, un.item_id AS un_item, un.catatan AS un_catatan
      FROM pinjaman_unit pu JOIN pinjaman_item pi ON pi.id = pu.pinjaman_item_id JOIN inventori_unit un ON un.id = pu.unit_id
      WHERE pi.pinjaman_id IN (SELECT value FROM json_each(?)) ORDER BY pu.id`).bind(ids),
  ]);
  const unitIkutBaris = new Map<number, UnitPinjaman[]>();
  for (const u of ru!.results as UnitPinjaman[]) {
    const a = unitIkutBaris.get(u.pinjaman_item_id) ?? [];
    a.push(u);
    unitIkutBaris.set(u.pinjaman_item_id, a);
  }
  for (const b of rb!.results as Omit<BarisItemPinjaman, "units">[]) {
    const a = out.get(b.pinjaman_id) ?? [];
    a.push({ ...b, units: unitIkutBaris.get(b.id) ?? [] });
    out.set(b.pinjaman_id, a);
  }
  return out;
}

/** Bilangan dikeluarkan (unit atau kuantiti pukal). */
export const keluar = (b: BarisItemPinjaman) => (b.i_jenis === "pukal" ? b.kuantiti_keluar : b.units.length);

/** Baris masih ada barang di luar? */
export const tertunggak = (b: BarisItemPinjaman) =>
  b.i_jenis === "pukal" ? b.kuantiti_keluar > 0 && !b.selesai : b.units.some((u) => u.pulang_pada === null);

export function barisKeApi(b: BarisItemPinjaman) {
  return {
    id: b.id,
    item: { id: b.item_id, kod: b.i_kod, nama: b.i_nama, jenis: b.i_jenis, thumbnailUrl: urlGambar(b.item_id, b.i_thumb, "thumbnail") },
    kuantiti: b.kuantiti,
    keluar: keluar(b),
    kuantitiPulang: b.kuantiti_pulang,
    selesai: b.i_jenis === "pukal" ? !!b.selesai : !tertunggak(b) && b.units.length > 0,
    catatanPulang: b.catatan_pulang,
    units: b.units.map((u) => ({
      id: u.id,
      unit: { id: u.unit_id, kod: u.un_kod, status: u.un_status },
      keluarPada: iso(u.keluar_pada),
      pulangPada: iso(u.pulang_pada),
      keadaan: u.keadaan_pulang,
      catatan: u.catatan,
    })),
  };
}

const orang = (id: string | null, name: string | null, email: string | null) => (id ? { id, name, email } : null);

export function pinjamanKeApi(p: BarisPinjaman) {
  return {
    id: p.id,
    kod: p.kod,
    status: p.status,
    pemohon: orang(p.pemohon_id, p.u_name, p.u_email),
    event: p.event_id && p.e_nama !== null ? { id: p.event_id, nama: p.e_nama } : null,
    tujuan: p.tujuan,
    tarikhAmbil: p.tarikh_ambil,
    tarikhPulang: p.tarikh_pulang,
    ringkasanItem: JSON.parse(p.ringkasan_json || "[]") as { nama: string; kuantiti: number }[],
    createdAt: iso(p.created_at),
  };
}

export function butiranKeApi(p: BarisPinjaman, baris: BarisItemPinjaman[], u: Pengguna) {
  return {
    ...pinjamanKeApi(p),
    sebab: p.sebab,
    catatan: p.catatan,
    baris: baris.map(barisKeApi),
    penyemak: orang(p.disemak_oleh, p.s_name, p.s_email),
    disemakPada: iso(p.disemak_pada),
    pengeluar: orang(p.dikeluarkan_oleh, p.k_name, p.k_email),
    dikeluarkanPada: iso(p.dikeluarkan_pada),
    dipulangkanPada: iso(p.dipulangkan_pada),
    kebenaran: {
      edit: bolehSunting(p, u),
      semak: bolehSemak(p, u),
      batal: bolehBatal(p, u),
      keluar: bolehKeluar(p, u),
      pulang: bolehPulang(p, u),
    },
  };
}
