import { MYT_MS, kiniMyt } from "./masa";

/**
 * Kiraan SKU automatik dari rekod disahkan sahaja (event Selesai, bahan Diluluskan), dipecahkan
 * ikut bulan (waktu Malaysia) — setara SkuKalkulator + FormulaSku.
 */

export const FORMULA_SKU = ["event_pic", "event_terlibat", "peserta_pic", "bahan_dihasilkan"] as const;
export type FormulaSku = (typeof FORMULA_SKU)[number];

export const LABEL_FORMULA: Record<FormulaSku, string> = {
  event_pic: "Event Selesai sebagai PIC",
  event_terlibat: "Event Selesai disertai (PIC atau pegawai bertugas)",
  peserta_pic: "Jumlah peserta sebenar (event sebagai PIC)",
  bahan_dihasilkan: "Bahan Diluluskan dimuat naik",
};
export const untukEvent = (f: FormulaSku) => f !== "bahan_dihasilkan";

export type BarisPetunjuk = {
  id: number; cawangan_id: string; kod: string; nama: string; formula: FormulaSku; jenis_event_id: number | null;
  jenis_bahan: string | null; susunan: number; aktif: number; je_nama: string | null;
};

export const PILIH_PETUNJUK = `SELECT p.*, je.nama AS je_nama FROM sku_petunjuk p LEFT JOIN jenis_event je ON je.id = p.jenis_event_id`;

export function keterangan(p: BarisPetunjuk) {
  let s = LABEL_FORMULA[p.formula];
  if (untukEvent(p.formula) && p.je_nama) s += ` — jenis ${p.je_nama}`;
  if (p.formula === "bahan_dihasilkan" && p.jenis_bahan) s += ` — jenis ${p.jenis_bahan}`;
  return s;
}

export const petunjukKeApi = (p: BarisPetunjuk) => ({
  id: p.id,
  kod: p.kod,
  nama: p.nama,
  formula: p.formula,
  jenisEventId: p.jenis_event_id,
  jenisBahan: p.jenis_bahan,
  keterangan: keterangan(p),
  susunan: p.susunan,
  aktif: !!p.aktif,
});

/** Tahun semasa waktu Malaysia. */
export const tahunKini = () => kiniMyt().getUTCFullYear();

export async function senaraiPetunjuk(db: D1Database, cawangan: string, aktifSahaja = true) {
  return (await db.prepare(
    `${PILIH_PETUNJUK} WHERE p.cawangan_id = ? ${aktifSahaja ? "AND p.aktif = 1" : ""} ORDER BY p.susunan, p.kod`,
  ).bind(cawangan).all<BarisPetunjuk>()).results;
}

export type Pegawai = { id: string; name: string; jawatan: string | null };

/** Pegawai aktif cawangan, ikut nama. */
export async function pegawaiCawangan(db: D1Database, cawangan: string) {
  return (await db.prepare("SELECT id, name, jawatan FROM users WHERE status = 'aktif' AND cawangan_id = ? ORDER BY name COLLATE NOCASE")
    .bind(cawangan).all<Pegawai>()).results;
}

const BULAN_EVENT = "CAST(strftime('%m', e.mula, '+8 hours') AS INTEGER)";

/** Satu pernyataan kiraan per petunjuk: baris (user_id, bulan 1–12, n). userIds null = semua. */
function kiraanStmt(db: D1Database, p: BarisPetunjuk, cawangan: string, tahun: number, userIds: string[] | null) {
  const dari = new Date(Date.UTC(tahun, 0, 1) - MYT_MS).toISOString();
  const hingga = new Date(Date.UTC(tahun + 1, 0, 1) - MYT_MS).toISOString();
  const ids = userIds === null ? null : JSON.stringify(userIds);
  const tapisUser = (k: string) => (ids === null ? "" : `AND ${k} IN (SELECT value FROM json_each(?))`);
  const tambah = ids === null ? [] : [ids];

  if (p.formula === "bahan_dihasilkan") {
    return db.prepare(
      `SELECT dimuat_naik_oleh AS user_id, CAST(substr(tarikh, 6, 2) AS INTEGER) AS bulan, COUNT(*) AS n FROM bahan
       WHERE cawangan_id = ? AND status = 'diluluskan' AND deleted_at IS NULL AND tarikh BETWEEN ? AND ?
         ${p.jenis_bahan ? "AND jenis = ?" : ""} ${tapisUser("dimuat_naik_oleh")} GROUP BY 1, 2`,
    ).bind(cawangan, `${tahun}-01-01`, `${tahun}-12-31`, ...(p.jenis_bahan ? [p.jenis_bahan] : []), ...tambah);
  }
  const asas = `e.cawangan_id = ? AND e.status = 'selesai' AND e.mula >= ? AND e.mula < ? ${p.jenis_event_id ? "AND e.jenis_event_id = ?" : ""}`;
  const nilai = [cawangan, dari, hingga, ...(p.jenis_event_id ? [p.jenis_event_id] : [])];
  if (p.formula === "event_pic") {
    return db.prepare(`SELECT e.pic_id AS user_id, ${BULAN_EVENT} AS bulan, COUNT(*) AS n FROM events e
      WHERE ${asas} ${tapisUser("e.pic_id")} GROUP BY 1, 2`).bind(...nilai, ...tambah);
  }
  if (p.formula === "peserta_pic") {
    return db.prepare(`SELECT e.pic_id AS user_id, ${BULAN_EVENT} AS bulan, SUM(l.peserta_sebenar) AS n FROM events e
      JOIN event_laporan l ON l.event_id = e.id WHERE ${asas} ${tapisUser("e.pic_id")} GROUP BY 1, 2`).bind(...nilai, ...tambah);
  }
  return db.prepare(`SELECT t.user_id, ${BULAN_EVENT} AS bulan, COUNT(DISTINCT e.id) AS n FROM events e
    JOIN (SELECT id AS event_id, pic_id AS user_id FROM events UNION SELECT event_id, user_id FROM event_pegawai) t ON t.event_id = e.id
    WHERE ${asas} ${tapisUser("t.user_id")} GROUP BY 1, 2`).bind(...nilai, ...tambah);
}

/** Pencapaian bulanan: userId → petunjukId → 12 nilai (Jan = indeks 0). */
export type Bulanan = Map<string, Map<number, number[]>>;

export async function bulanan(db: D1Database, cawangan: string, tahun: number, petunjuk: BarisPetunjuk[], userIds: string[] | null) {
  const out: Bulanan = new Map();
  if (!petunjuk.length || (userIds !== null && !userIds.length)) return out;
  const hasil = await db.batch<{ user_id: string; bulan: number; n: number }>(
    petunjuk.map((p) => kiraanStmt(db, p, cawangan, tahun, userIds)),
  );
  petunjuk.forEach((p, i) => {
    for (const r of hasil[i]!.results) {
      if (!out.has(r.user_id)) out.set(r.user_id, new Map());
      const m = out.get(r.user_id)!;
      if (!m.has(p.id)) m.set(p.id, Array(12).fill(0));
      m.get(p.id)![r.bulan - 1]! += Number(r.n);
    }
  });
  return out;
}

/** Sasaran berkesan: petunjukId → (userId | '*') → nilai. */
export type Sasaran = Map<number, Map<string, number>>;

export async function sasaran(db: D1Database, petunjukIds: number[], tahun: number): Promise<Sasaran> {
  const out: Sasaran = new Map();
  if (!petunjukIds.length) return out;
  const rows = (await db.prepare(
    "SELECT petunjuk_id, user_id, sasaran FROM sku_sasaran WHERE petunjuk_id IN (SELECT value FROM json_each(?)) AND tahun = ?",
  ).bind(JSON.stringify(petunjukIds), tahun).all<{ petunjuk_id: number; user_id: string | null; sasaran: number }>()).results;
  for (const r of rows) {
    if (!out.has(r.petunjuk_id)) out.set(r.petunjuk_id, new Map());
    out.get(r.petunjuk_id)!.set(r.user_id ?? "*", r.sasaran);
  }
  return out;
}

export const sasaranUntuk = (s: Sasaran, petunjukId: number, userId: string) =>
  s.get(petunjukId)?.get(userId) ?? s.get(petunjukId)?.get("*") ?? null;

/** Baris pencapaian seorang pegawai. */
export function baris(petunjuk: BarisPetunjuk[], b: Bulanan, s: Sasaran, userId: string) {
  return petunjuk.map((p) => {
    const bulan = b.get(userId)?.get(p.id) ?? Array(12).fill(0);
    const capai = bulan.reduce((a: number, n: number) => a + n, 0);
    const target = sasaranUntuk(s, p.id, userId);
    return {
      petunjukId: p.id,
      sasaran: target,
      pencapaian: capai,
      peratus: target ? Math.round((capai / target) * 100) : null,
      bulanan: bulan,
    };
  });
}
