import { RalatHttp } from "./http";
import { ada, type Pengguna } from "./jenis";
import { iso } from "./masa";

/** Setara config/inventori.php. */
export const INV = {
  kodPrefix: "INV",
  gambarHadMb: 10,
  gambarMime: ["image/jpeg", "image/png", "image/webp"],
  importMaksBaris: 1000,
  /** Had tambahan Workers percuma (100k tulisan D1 sehari): jumlah unit baharu setiap import. */
  importMaksUnit: 2000,
  maksUnitSekali: 200,
};

export const JENIS_ITEM = ["berunit", "pukal"] as const;
export const STATUS_UNIT = ["dalam_stor", "dipinjam", "penyelenggaraan", "hilang", "dilupus"] as const;
export const STATUS_UNIT_MANUAL = ["dalam_stor", "penyelenggaraan", "hilang", "dilupus"] as const;
export const STATUS_PINJAMAN = ["dimohon", "diluluskan", "ditolak", "dikeluarkan", "lewat", "dipulangkan", "dibatalkan"] as const;
export type StatusPinjaman = (typeof STATUS_PINJAMAN)[number];
/** Barang di luar stor. */
export const STATUS_KELUAR: StatusPinjaman[] = ["dikeluarkan", "lewat"];
/** Menempah barang (mengurangkan ketersediaan). */
export const STATUS_TEMPAH: StatusPinjaman[] = ["diluluskan", "dikeluarkan", "lewat"];
export const senaraiSql = (xs: readonly string[]) => xs.map((x) => `'${x}'`).join(",");

/** Pengurus Stor (atau superadmin) mengurus inventori. */
export const bolehUrus = (u: Pengguna) => ada(u, "pengurus_stor", "superadmin");

/** Corak LIKE dengan escape (`... LIKE ? ESCAPE '\'`). */
export const suka = (t: string) => `%${t.replace(/[\\%_]/g, (m) => `\\${m}`)}%`;

// ── Pengawal batch (setara lockForUpdate dalam transaksi) ─────────────────────

/** Pernyataan pengawal: syarat SQL mesti benar ketika batch dijalankan, jika tidak seluruh batch dibatalkan. */
export const penjaga = (db: D1Database, syarat: string, ...nilai: unknown[]) =>
  db.prepare(`INSERT INTO penjaga (v) VALUES ((SELECT CASE WHEN ${syarat} THEN 1 ELSE 0 END))`).bind(...nilai);

export const KONFLIK = () =>
  new RalatHttp(409, { error: "conflict", message: "Data telah berubah oleh pengguna lain. Muat semula dan cuba lagi." });

/** db.batch() (satu transaksi) + buang baris pengawal; pengawal/CHECK gagal → 409. */
export async function batchDijaga(db: D1Database, stmts: D1PreparedStatement[]) {
  try {
    return await db.batch([...stmts, db.prepare("DELETE FROM penjaga")]);
  } catch (e) {
    if (/CHECK constraint failed/i.test(String((e as Error)?.message ?? e))) throw KONFLIK();
    throw e;
  }
}

// ── Pernyataan tulis ──────────────────────────────────────────────────────────

export type Pergerakan = {
  item_id: string; jenis: string; unit_id?: string | null; kuantiti?: number | null; dari?: string | null; ke?: string | null;
  catatan?: string | null; pinjaman_id?: string | null; user_id: string | null;
};

export const pergerakanStmt = (db: D1Database, g: Pergerakan, masa: string) =>
  db.prepare(
    `INSERT INTO inventori_pergerakan (item_id, unit_id, jenis, kuantiti, dari, ke, catatan, pinjaman_id, user_id, created_at)
     VALUES (?,?,?,?,?,?,?,?,?,?)`,
  ).bind(g.item_id, g.unit_id ?? null, g.jenis, g.kuantiti ?? null, g.dari ?? null, g.ke ?? null, g.catatan ?? null,
    g.pinjaman_id ?? null, g.user_id, masa);

export type ItemBaharu = {
  id: string; nama: string; kategoriId: number | null; kategoriBaru?: string | null; jenis: "berunit" | "pukal"; kuantiti: number;
  lokasi: string | null; nilai: string | null; keterangan: string | null;
};

/**
 * Daftar item (satu atau ribuan) dalam 3 pernyataan berasaskan set — jimat CPU Worker (had 10 ms).
 * Kod INV-#### dijana dalam SQL (selamat serentak: D1 menjalankan batch secara bersiri).
 * Unit berunit mendapat kod INV-####-01.., dan sejarah `jenisPergerakan` direkod.
 */
export function ciptaItemStmts(
  db: D1Database, cawangan: string, userId: string, items: ItemBaharu[], jenisPergerakan: string, masa: string,
): D1PreparedStatement[] {
  const json = JSON.stringify(items);
  const p = INV.kodPrefix.length + 2; // "INV-" → nombor bermula aksara ke-5
  return [
    db.prepare(
      `INSERT INTO inventori_item (id, cawangan_id, kod, nama, kategori_inventori_id, jenis, kuantiti, lokasi_simpanan, nilai,
         keterangan, dicipta_oleh, created_at, updated_at)
       SELECT j.value ->> '$.id', ?1,
         '${INV.kodPrefix}-' || printf('%04d', (SELECT COALESCE(MAX(CAST(substr(kod, ${p}) AS INTEGER)), 0) FROM inventori_item
           WHERE cawangan_id = ?1 AND kod LIKE '${INV.kodPrefix}-%') + j.key + 1),
         j.value ->> '$.nama',
         COALESCE(j.value ->> '$.kategoriId',
           (SELECT id FROM kategori_inventori WHERE nama = j.value ->> '$.kategoriBaru' ORDER BY id DESC LIMIT 1)),
         j.value ->> '$.jenis', CASE WHEN j.value ->> '$.jenis' = 'pukal' THEN j.value ->> '$.kuantiti' ELSE 0 END,
         j.value ->> '$.lokasi', j.value ->> '$.nilai', j.value ->> '$.keterangan', ?2, ?3, ?3
       FROM json_each(?4) j ORDER BY j.key`,
    ).bind(cawangan, userId, masa, json),
    db.prepare(
      `INSERT INTO inventori_unit (id, item_id, kod, status, created_at, updated_at)
       WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ${INV.maksUnitSekali})
       SELECT lower(hex(randomblob(13))), it.id, it.kod || '-' || printf('%02d', n.i), 'dalam_stor', ?1, ?1
       FROM json_each(?2) j JOIN inventori_item it ON it.id = j.value ->> '$.id'
       JOIN n ON j.value ->> '$.jenis' = 'berunit' AND n.i <= j.value ->> '$.kuantiti'
       ORDER BY j.key, n.i`,
    ).bind(masa, json),
    db.prepare(
      `INSERT INTO inventori_pergerakan (item_id, jenis, kuantiti, user_id, created_at)
       SELECT j.value ->> '$.id', ?1, j.value ->> '$.kuantiti', ?2, ?3 FROM json_each(?4) j
       WHERE j.value ->> '$.jenis' = 'pukal' OR j.value ->> '$.kuantiti' > 0 ORDER BY j.key`,
    ).bind(jenisPergerakan, userId, masa, json),
  ];
}

/** Tambah `bilangan` unit pada item berunit sedia ada (kod bersambung dari yang terbesar). */
export function tambahUnitStmts(db: D1Database, itemId: string, bilangan: number, userId: string, jenis: string, masa: string) {
  return [
    db.prepare(
      `INSERT INTO inventori_unit (id, item_id, kod, status, created_at, updated_at)
       WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ?2)
       SELECT lower(hex(randomblob(13))), it.id,
         it.kod || '-' || printf('%02d', COALESCE((SELECT MAX(CAST(substr(u.kod, length(it.kod) + 2) AS INTEGER))
           FROM inventori_unit u WHERE u.item_id = it.id), 0) + n.i),
         'dalam_stor', ?3, ?3
       FROM inventori_item it, n WHERE it.id = ?1 ORDER BY n.i`,
    ).bind(itemId, bilangan, masa),
    pergerakanStmt(db, { item_id: itemId, jenis, kuantiti: bilangan, user_id: userId }, masa),
  ];
}

/** Audit dengan data dibaca dari baris (cth. kod yang dijana SQL dalam batch yang sama). */
export const auditSqlStmt = (
  db: D1Database, userId: string | null, tindakan: string, entiti: string, jadual: string, id: string, dataSql: string, masa: string,
) =>
  db.prepare(
    `INSERT INTO audit_logs (user_id, tindakan, entiti, entiti_id, data, ip, created_at)
     SELECT ?, ?, ?, id, ${dataSql}, NULL, ? FROM ${jadual} WHERE id = ?`,
  ).bind(userId, tindakan, entiti, masa, id);

// ── Baca & bentuk API ─────────────────────────────────────────────────────────

export type BarisItem = {
  id: string; cawangan_id: string; kod: string; nama: string; kategori_inventori_id: number; k_nama: string | null;
  jenis: "berunit" | "pukal"; kuantiti: number; lokasi_simpanan: string | null; nilai: string | null; keterangan: string | null;
  gambar_key: string | null; thumbnail_key: string | null; gambar_saiz: number | null; created_at: string;
  n_dalam_stor: number; n_dipinjam: number; n_penyelenggaraan: number; n_hilang: number;
};

const kiraUnit = (s: string) => `(SELECT count(*) FROM inventori_unit u WHERE u.item_id = i.id AND u.status = '${s}') AS n_${s}`;
export const PILIH_ITEM = `SELECT i.*, k.nama AS k_nama, ${["dalam_stor", "dipinjam", "penyelenggaraan", "hilang"].map(kiraUnit).join(", ")}
  FROM inventori_item i LEFT JOIN kategori_inventori k ON k.id = i.kategori_inventori_id`;

/** URL gambar melalui Worker; `v` berubah bila gambar ditukar (cache pelayar). */
export const urlGambar = (itemId: string, key: string | null, jenis: "gambar" | "thumbnail") =>
  key ? `/api/inventori/${itemId}/${jenis}?v=${key.split("/").pop()!.replace(/\.\w+$/, "").slice(-10)}` : null;

export function ringkasan(i: BarisItem) {
  if (i.jenis === "pukal") return { jumlah: i.kuantiti, tersedia: i.kuantiti };
  return {
    jumlah: i.n_dalam_stor + i.n_dipinjam + i.n_penyelenggaraan + i.n_hilang,
    tersedia: i.n_dalam_stor, dipinjam: i.n_dipinjam, penyelenggaraan: i.n_penyelenggaraan, hilang: i.n_hilang,
  };
}

export function itemKeApi(i: BarisItem) {
  return {
    id: i.id,
    kod: i.kod,
    nama: i.nama,
    kategori: i.k_nama !== null ? { id: i.kategori_inventori_id, nama: i.k_nama } : null,
    jenis: i.jenis,
    lokasiSimpanan: i.lokasi_simpanan,
    ringkasan: ringkasan(i),
    thumbnailUrl: urlGambar(i.id, i.thumbnail_key, "thumbnail"),
  };
}

export type BarisUnit = { id: string; item_id: string; kod: string; status: string; catatan: string | null; updated_at: string };
export const unitKeApi = (u: BarisUnit) => ({ id: u.id, kod: u.kod, status: u.status, catatan: u.catatan, dikemaskini: iso(u.updated_at) });

/** Item aktif (tidak dipadam) dalam cawangan. */
export const cariItem = (db: D1Database, id: string, cawangan: string) =>
  db.prepare(`${PILIH_ITEM} WHERE i.id = ? AND i.cawangan_id = ? AND i.deleted_at IS NULL`).bind(id, cawangan).first<BarisItem>();

export async function butiranItem(db: D1Database, id: string, cawangan: string, u: Pengguna) {
  const [ri, ru] = await db.batch([
    db.prepare(`${PILIH_ITEM} WHERE i.id = ? AND i.cawangan_id = ? AND i.deleted_at IS NULL`).bind(id, cawangan),
    db.prepare(
      `SELECT un.*, p.id AS p_id, p.kod AS p_kod, p.tarikh_pulang AS p_pulang, p.status AS p_status
       FROM inventori_unit un
       LEFT JOIN pinjaman_unit pu ON pu.unit_id = un.id AND pu.pulang_pada IS NULL
       LEFT JOIN pinjaman_item pi ON pi.id = pu.pinjaman_item_id
       LEFT JOIN pinjaman p ON p.id = pi.pinjaman_id
       WHERE un.item_id = ? ORDER BY length(un.kod), un.kod`,
    ).bind(id),
  ]);
  const i = ri!.results[0] as BarisItem | undefined;
  if (!i) return null;
  type U = BarisUnit & { p_id: string | null; p_kod: string; p_pulang: string; p_status: string };
  const units = i.jenis === "berunit"
    ? (ru!.results as U[]).map((x) => ({
        ...unitKeApi(x),
        pinjaman: x.p_id ? { id: x.p_id, kod: x.p_kod, tarikhPulang: x.p_pulang, status: x.p_status } : null,
      }))
    : [];
  return {
    ...itemKeApi(i),
    kuantiti: i.kuantiti,
    nilai: i.nilai,
    keterangan: i.keterangan,
    gambarUrl: urlGambar(i.id, i.gambar_key, "gambar"),
    units,
    createdAt: iso(i.created_at),
    kebenaran: { urus: bolehUrus(u) },
  };
}

// ── Ketersediaan (setara App\Services\Ketersediaan) ───────────────────────────

export type Ketersediaan = { kapasiti: number; ditempah: number; tersedia: number };

/**
 * Berapa unit/kuantiti boleh dipinjam bagi julat tarikh (YYYY-MM-DD, termasuk hari mula & akhir).
 * Tempahan = pinjaman Diluluskan/Dikeluarkan/Lewat yang bertindih; Lewat berterusan sehingga dipulangkan.
 */
export async function ketersediaan(
  db: D1Database, itemIds: string[], dari: string, hingga: string, kecualiId: string | null = null,
): Promise<Map<string, Ketersediaan>> {
  const out = new Map<string, Ketersediaan>();
  if (!itemIds.length) return out;
  const ids = JSON.stringify(itemIds);
  const DALAM = "IN (SELECT value FROM json_each(?1))";
  const [ri, ru, rp, rt] = await db.batch([
    db.prepare(`SELECT id, jenis, kuantiti FROM inventori_item WHERE id ${DALAM}`).bind(ids),
    db.prepare(`SELECT item_id, count(*) AS n FROM inventori_unit WHERE item_id ${DALAM} AND status IN ('dalam_stor','dipinjam')
      GROUP BY item_id`).bind(ids),
    db.prepare(`SELECT pi.item_id, SUM(pi.kuantiti_keluar - pi.kuantiti_pulang) AS n FROM pinjaman_item pi
      JOIN pinjaman p ON p.id = pi.pinjaman_id
      WHERE pi.item_id ${DALAM} AND p.status IN (${senaraiSql(STATUS_KELUAR)}) AND pi.selesai = 0 GROUP BY pi.item_id`).bind(ids),
    db.prepare(`SELECT pi.item_id, pi.kuantiti, pi.kuantiti_keluar, pi.selesai, p.status,
        (SELECT count(*) FROM pinjaman_unit pu WHERE pu.pinjaman_item_id = pi.id AND pu.pulang_pada IS NULL) AS unit_keluar
      FROM pinjaman_item pi JOIN pinjaman p ON p.id = pi.pinjaman_id
      WHERE pi.item_id ${DALAM} AND p.status IN (${senaraiSql(STATUS_TEMPAH)}) AND (?4 IS NULL OR p.id != ?4)
        AND p.tarikh_ambil <= ?3 AND (p.tarikh_pulang >= ?2 OR p.status = 'lewat')`).bind(ids, dari, hingga, kecualiId),
  ]);
  const items = new Map((ri!.results as { id: string; jenis: string; kuantiti: number }[]).map((x) => [x.id, x]));
  const peta = (r: D1Result) => new Map((r.results as { item_id: string; n: number }[]).map((x) => [x.item_id, Number(x.n)]));
  const kapUnit = peta(ru!);
  const pukalLuar = peta(rp!);
  const tempah = new Map<string, number>();
  type T = { item_id: string; kuantiti: number; kuantiti_keluar: number; selesai: number; status: string; unit_keluar: number };
  for (const r of rt!.results as T[]) {
    const it = items.get(r.item_id);
    if (!it) continue;
    const q = r.status === "diluluskan" ? r.kuantiti : it.jenis === "pukal" ? (r.selesai ? 0 : r.kuantiti_keluar) : r.unit_keluar;
    tempah.set(r.item_id, (tempah.get(r.item_id) ?? 0) + q);
  }
  for (const [id, it] of items) {
    const kapasiti = it.jenis === "pukal" ? it.kuantiti + (pukalLuar.get(id) ?? 0) : (kapUnit.get(id) ?? 0);
    const ditempah = tempah.get(id) ?? 0;
    out.set(id, { kapasiti, ditempah, tersedia: Math.max(0, kapasiti - ditempah) });
  }
  return out;
}
