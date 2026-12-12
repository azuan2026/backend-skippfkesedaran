import { Hono } from "hono";
import { z } from "zod";
import { sekarang, ulid } from "../lib/asas";
import { auditStmt } from "../lib/audit";
import { cawanganDari } from "../lib/event";
import { RalatHttp, badanJson, kueri, ralatSah, sahkan } from "../lib/http";
import {
  INV, JENIS_ITEM, PILIH_ITEM, STATUS_UNIT_MANUAL, auditSqlStmt, batchDijaga, butiranItem, cariItem, ciptaItemStmts, itemKeApi,
  penjaga, pergerakanStmt, suka, tambahUnitStmts, unitKeApi, type BarisItem, type BarisUnit, type ItemBaharu,
} from "../lib/inventori";
import type { AppEnv, Ctx, Pengguna } from "../lib/jenis";
import { iso } from "../lib/masa";
import { intL, ralatZod } from "../lib/sah";
import { penggunaWajib, peranan, wajibLogin } from "../lib/sesi";
import { hidangFail, semakKuota, sniff } from "../lib/storan";

const HAL = 24;
const tidakJumpa = () => new RalatHttp(404, { error: "not_found", message: "Item tidak dijumpai." });
const tidakSah = (medan: string, mesej: string) => ralatSah({ [medan]: [mesej] });
const konflik = (message: string) => new RalatHttp(409, { error: "conflict", message });
const urus = peranan("pengurus_stor", "superadmin");
const caw = (c: Ctx, me: Pengguna) => cawanganDari(me, c.env);
const mimeKey = (k: string) => (k.endsWith(".png") ? "image/png" : k.endsWith(".webp") ? "image/webp" : "image/jpeg");

async function item(c: Ctx, id: string, me: Pengguna): Promise<BarisItem> {
  const i = await cariItem(c.env.DB, id, caw(c, me));
  if (!i) throw tidakJumpa();
  return i;
}

const butiran = async (c: Ctx, id: string, me: Pengguna) => (await butiranItem(c.env.DB, id, caw(c, me), me))!;

// ── Pengesahan borang item (setara rules() + messages()) ─────────────────────

const NOMBOR = /^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/;
const nilaiL = z.preprocess(
  (v) => (typeof v === "string" && NOMBOR.test(v.trim()) ? Number(v) : v),
  z.number({ error: "Nilai mesti nombor." }).min(0, { error: "Nilai tidak boleh negatif." }).max(9_999_999_999, { error: "Nilai terlalu besar." }),
);
const teks = (maks: number, mesej: string) => z.string({ error: mesej }).max(maks, { error: mesej });

function skemaItem(separa: boolean) {
  const wajib = <T extends z.ZodType>(s: T) => (separa ? s.optional() : s);
  return z.object({
    nama: wajib(z.string({ error: "Nama item diperlukan." }).trim().min(1, { error: "Nama item diperlukan." })
      .max(200, { error: "Nama terlalu panjang (maks 200 aksara)." })),
    kategoriId: wajib(intL("Pilih kategori.")),
    lokasiSimpanan: teks(200, "Lokasi terlalu panjang.").nullish(),
    nilai: nilaiL.nullish(),
    keterangan: teks(2000, "Keterangan terlalu panjang.").nullish(),
    ...(separa ? {} : {
      jenis: z.enum(JENIS_ITEM, { error: "Pilih jenis item." }),
      kuantiti: intL("Kuantiti diperlukan.").pipe(z.number().min(0, { error: "Kuantiti tidak boleh negatif." })
        .max(1_000_000, { error: "Kuantiti terlalu besar." })),
    }),
  });
}

const duaTitik = (n: number | null | undefined) => (n === null || n === undefined ? null : n.toFixed(2));

async function sahItem(c: Ctx, separa: boolean) {
  const data = await badanJson(c);
  const r = skemaItem(separa).safeParse(data);
  const err = r.success ? {} : ralatZod(r.error);
  const d = (r.success ? r.data : {}) as Partial<z.infer<ReturnType<typeof skemaItem>>> & { jenis?: string; kuantiti?: number };
  if (!err.kategoriId && d.kategoriId !== undefined
    && !(await c.env.DB.prepare("SELECT 1 FROM kategori_inventori WHERE id = ? AND aktif = 1").bind(d.kategoriId).first())) {
    err.kategoriId = ["Kategori tidak sah."];
  }
  if (Object.keys(err).length) throw ralatSah(err);
  return { d, ada: (k: string) => Object.prototype.hasOwnProperty.call(data, k) };
}

// ── Import (setara parseRow) ─────────────────────────────────────────────────

const JENIS_ALIAS: Record<string, "berunit" | "pukal"> = { berunit: "berunit", unit: "berunit", u: "berunit", pukal: "pukal", p: "pukal", kuantiti: "pukal" };

function huraiBaris(raw: Record<string, unknown>) {
  const s = (k: string) => String(raw[k] ?? "").trim();
  const jenis = JENIS_ALIAS[s("jenis").toLowerCase()] ?? null;
  const qty = s("kuantiti");
  const nilai = s("nilai").replace(/,|RM|rm| /g, "");
  const potong = (t: string, n: number) => Array.from(t).slice(0, n).join("");
  return {
    nama: potong(s("nama"), 200),
    kategori: potong(s("kategori"), 200),
    jenis,
    kuantiti: qty === "" ? (jenis === "berunit" ? 1 : null) : /^\d+$/.test(qty) ? Number(qty) : null,
    lokasi: potong(s("lokasiSimpanan"), 200),
    nilai: nilai === "" ? null : NOMBOR.test(nilai) && Number(nilai) >= 0 ? Number(nilai).toFixed(2) : (false as const),
    keterangan: potong(s("keterangan"), 2000),
  };
}

const IMPORT = z.object({
  baris: z.array(z.record(z.string(), z.unknown(), { error: "Baris tidak sah." }), { error: "Tiada baris untuk diimport." })
    .min(1, { error: "Tiada baris untuk diimport." })
    .max(INV.importMaksBaris, { error: `Maksimum ${INV.importMaksBaris} baris sekali import.` }),
  simpan: z.boolean({ error: "Nilai simpan tidak sah." }),
  kategoriBaharu: z.boolean().optional(),
});

// ── Laluan ───────────────────────────────────────────────────────────────────

export const laluanInventori = new Hono<AppEnv>()
  .use(wajibLogin())

  .get("/", async (c) => {
    const me = penggunaWajib(c);
    const f = sahkan(z.object({
      q: z.string().max(100).nullish(),
      kategoriId: intL("Kategori tidak sah.").nullish(),
      jenis: z.enum(JENIS_ITEM, { error: "Jenis tidak sah." }).nullish(),
      status: z.enum(["tersedia", "dipinjam", "penyelenggaraan", "hilang"], { error: "Status tidak sah." }).nullish(),
      page: intL().pipe(z.number().min(1)).nullish(),
    }), kueri(c));
    const syarat = ["i.cawangan_id = ?", "i.deleted_at IS NULL"];
    const nilai: unknown[] = [caw(c, me)];
    if (f.q) {
      const s = (kol: string) => `${kol} LIKE ? ESCAPE '\\'`;
      syarat.push(`(${s("i.nama")} OR ${s("i.kod")} OR ${s("i.lokasi_simpanan")}
        OR EXISTS (SELECT 1 FROM inventori_unit u WHERE u.item_id = i.id AND ${s("u.kod")}))`);
      nilai.push(...Array(4).fill(suka(f.q)));
    }
    if (f.kategoriId) syarat.push("i.kategori_inventori_id = ?"), nilai.push(f.kategoriId);
    if (f.jenis) syarat.push("i.jenis = ?"), nilai.push(f.jenis);
    if (f.status === "tersedia") {
      syarat.push(`((i.jenis = 'pukal' AND i.kuantiti > 0)
        OR EXISTS (SELECT 1 FROM inventori_unit u WHERE u.item_id = i.id AND u.status = 'dalam_stor'))`);
    } else if (f.status) {
      syarat.push("EXISTS (SELECT 1 FROM inventori_unit u WHERE u.item_id = i.id AND u.status = ?)");
      nilai.push(f.status);
    }
    const page = f.page ?? 1;
    const where = syarat.join(" AND ");
    const [rk, rd] = await c.env.DB.batch([
      c.env.DB.prepare(`SELECT count(*) AS n FROM inventori_item i WHERE ${where}`).bind(...nilai),
      c.env.DB.prepare(`${PILIH_ITEM} WHERE ${where} ORDER BY i.kod LIMIT ? OFFSET ?`).bind(...nilai, HAL, (page - 1) * HAL),
    ]);
    return c.json({
      data: (rd!.results as BarisItem[]).map(itemKeApi),
      page,
      pageSize: HAL,
      total: (rk!.results[0] as { n: number }).n,
    });
  })

  /** Ringkasan stor ikut kategori (kad berwarna dashboard & inventori). */
  .get("/ringkasan", async (c) => {
    const me = penggunaWajib(c);
    const cw = caw(c, me);
    const db = c.env.DB;
    const [rk, rp] = await db.batch([
      db.prepare(
        `SELECT k.id, k.nama,
           COUNT(i.id) AS item,
           COALESCE(SUM(CASE WHEN i.jenis = 'pukal' THEN i.kuantiti ELSE 0 END), 0) AS stokPukal,
           COALESCE(SUM((SELECT COUNT(*) FROM inventori_unit u WHERE u.item_id = i.id AND u.status <> 'dilupus')), 0) AS unit,
           COALESCE(SUM((SELECT COUNT(*) FROM inventori_unit u WHERE u.item_id = i.id AND u.status = 'dalam_stor')), 0) AS unitTersedia,
           COALESCE(SUM((SELECT COUNT(*) FROM inventori_unit u WHERE u.item_id = i.id AND u.status = 'dipinjam')), 0) AS unitDipinjam
         FROM kategori_inventori k
         JOIN inventori_item i ON i.kategori_inventori_id = k.id AND i.cawangan_id = ? AND i.deleted_at IS NULL
         GROUP BY k.id, k.nama ORDER BY item DESC, k.nama`,
      ).bind(cw),
      db.prepare(
        `SELECT SUM(status IN ('dikeluarkan','lewat')) AS aktif, SUM(status = 'lewat') AS lewat, SUM(status = 'dimohon') AS dimohon
         FROM pinjaman WHERE cawangan_id = ?`,
      ).bind(cw),
    ]);
    type K = { id: number; nama: string; item: number; stokPukal: number; unit: number; unitTersedia: number; unitDipinjam: number };
    const kategori = rk!.results as K[];
    const p = (rp!.results[0] ?? {}) as { aktif: number | null; lewat: number | null; dimohon: number | null };
    const jumlah = kategori.reduce(
      (a, k) => ({
        item: a.item + k.item, unit: a.unit + k.unit, unitTersedia: a.unitTersedia + k.unitTersedia,
        unitDipinjam: a.unitDipinjam + k.unitDipinjam, stokPukal: a.stokPukal + k.stokPukal,
      }),
      { item: 0, unit: 0, unitTersedia: 0, unitDipinjam: 0, stokPukal: 0 },
    );
    return c.json({
      data: { kategori, jumlah, pinjaman: { aktif: p.aktif ?? 0, lewat: p.lewat ?? 0, dimohon: p.dimohon ?? 0 } },
    });
  })

  /** Selesaikan kod yang diimbas (unit atau item) → id. */
  .get("/kod/:kod", async (c) => {
    const me = penggunaWajib(c);
    const kod = decodeURIComponent(c.req.param("kod")).trim().toUpperCase();
    const cw = caw(c, me);
    const u = await c.env.DB.prepare(
      `SELECT un.id, un.item_id, un.kod FROM inventori_unit un JOIN inventori_item i ON i.id = un.item_id
       WHERE un.kod = ? AND i.cawangan_id = ? AND i.deleted_at IS NULL LIMIT 1`,
    ).bind(kod, cw).first<{ id: string; item_id: string; kod: string }>();
    if (u) return c.json({ data: { itemId: u.item_id, unitId: u.id, kod: u.kod } });
    const i = await c.env.DB.prepare("SELECT id, kod FROM inventori_item WHERE kod = ? AND cawangan_id = ? AND deleted_at IS NULL")
      .bind(kod, cw).first<{ id: string; kod: string }>();
    if (i) return c.json({ data: { itemId: i.id, unitId: null, kod: i.kod } });
    throw new RalatHttp(404, { error: "not_found", message: `Kod ${kod} tidak dijumpai.` });
  })

  .post("/", urus, async (c) => {
    const me = penggunaWajib(c);
    const { d } = await sahItem(c, false);
    if (d.jenis === "berunit" && d.kuantiti! > INV.maksUnitSekali) {
      throw tidakSah("kuantiti", `Maksimum ${INV.maksUnitSekali} unit sekali daftar.`);
    }
    const id = ulid();
    const masa = sekarang();
    const baru: ItemBaharu = {
      id, nama: d.nama!, kategoriId: d.kategoriId!, jenis: d.jenis as ItemBaharu["jenis"], kuantiti: d.kuantiti!,
      lokasi: d.lokasiSimpanan ?? null, nilai: duaTitik(d.nilai), keterangan: d.keterangan ?? null,
    };
    await c.env.DB.batch([
      ...ciptaItemStmts(c.env.DB, caw(c, me), me.id, [baru], "daftar", masa),
      auditSqlStmt(c.env.DB, me.id, "inventori.cipta", "inventori_item", "inventori_item", id,
        "json_object('kod', kod, 'nama', nama)", masa),
    ]);
    return c.json({ data: await butiran(c, id, me) }, 201);
  })

  /** Import pukal dari hamparan (baris dihurai oleh frontend). `simpan: false` = semak sahaja; semua-atau-tiada. */
  .post("/import", urus, async (c) => {
    const me = penggunaWajib(c);
    const p = sahkan(IMPORT, await badanJson(c));
    const db = c.env.DB;
    const semuaKat = (await db.prepare("SELECT id, nama, aktif FROM kategori_inventori ORDER BY id").all<{ id: number; nama: string; aktif: number }>()).results;
    const kategori = new Map<string, number>();
    for (const k of semuaKat) {
      const key = k.nama.trim().toLowerCase();
      if (!kategori.has(key)) kategori.set(key, k.id);
    }
    const ciptaBaru = p.kategoriBaharu ?? false;
    const ralat: { baris: number; nama: string; mesej: string }[] = [];
    const hilang = new Map<string, string>();
    const rows = p.baris.map((raw, i) => {
      const r = huraiBaris(raw);
      const e: string[] = [];
      if (r.nama === "") e.push("Nama kosong");
      if (r.jenis === null) e.push('Jenis mesti "berunit" atau "pukal"');
      if (r.kuantiti === null || r.kuantiti < 0) e.push("Kuantiti mesti nombor 0 atau lebih");
      else if (r.jenis === "berunit" && r.kuantiti > INV.maksUnitSekali) e.push(`Terlalu banyak unit (maks ${INV.maksUnitSekali})`);
      if (r.nilai === false) e.push("Nilai bukan nombor");
      const key = r.kategori.toLowerCase();
      if (r.kategori === "") e.push("Kategori kosong");
      else if (!kategori.has(key)) {
        if (ciptaBaru) { if (!hilang.has(key)) hilang.set(key, r.kategori); }
        else e.push(`Kategori "${r.kategori}" tiada`);
      }
      if (e.length) ralat.push({ baris: i + 2, nama: r.nama, mesej: e.join("; ") });
      return r;
    });
    const unit = rows.reduce((n, r) => n + (r.jenis === "berunit" ? r.kuantiti ?? 0 : 0), 0);
    if (unit > INV.importMaksUnit && !ralat.length) {
      ralat.push({ baris: 0, nama: "", mesej: `Jumlah unit ${unit} melebihi had ${INV.importMaksUnit} sekali import. Pecahkan fail kepada beberapa bahagian.` });
    }
    const ringkas = {
      jumlahBaris: rows.length,
      ralat,
      kategoriBaharu: [...hilang.values()],
      unit,
      dicipta: 0,
      kategoriSah: semuaKat.filter((k) => k.aktif).map((k) => k.nama).sort((a, b) => a.localeCompare(b)),
    };
    if (ralat.length || !p.simpan) return c.json({ data: ringkas }, ralat.length && p.simpan ? 422 : 200);

    const masa = sekarang();
    const items: ItemBaharu[] = rows.map((r) => {
      const key = r.kategori.toLowerCase();
      return {
        id: ulid(), nama: r.nama, kategoriId: kategori.get(key) ?? null, kategoriBaru: kategori.has(key) ? null : hilang.get(key)!,
        jenis: r.jenis!, kuantiti: r.kuantiti!, lokasi: r.lokasi || null, nilai: r.nilai || null, keterangan: r.keterangan || null,
      };
    });
    await db.batch([
      ...[...hilang.values()].map((nama) =>
        db.prepare("INSERT INTO kategori_inventori (nama, aktif, created_at, updated_at) VALUES (?, 1, ?, ?)").bind(nama, masa, masa)),
      ...ciptaItemStmts(db, caw(c, me), me.id, items, "import", masa),
      auditStmt(db, me.id, "inventori.import", "inventori_item", null, { bilangan: items.length, kategoriBaharu: [...hilang.values()] }),
    ]);
    return c.json({ data: { ...ringkas, dicipta: items.length } }, 201);
  })

  /** Data label QR (item pukal: satu label; berunit: satu label setiap unit yang belum dilupus). */
  .post("/label", urus, async (c) => {
    const me = penggunaWajib(c);
    const { ids } = sahkan(z.object({
      ids: z.array(z.string(), { error: "Pilih item." }).min(1, { error: "Pilih item." }).max(200, { error: "Maksimum 200 item." }),
    }), await badanJson(c));
    const [ri, ru] = await c.env.DB.batch([
      c.env.DB.prepare(`SELECT i.id, i.kod, i.nama, i.jenis, k.nama AS k_nama FROM inventori_item i
        LEFT JOIN kategori_inventori k ON k.id = i.kategori_inventori_id
        WHERE i.id IN (SELECT value FROM json_each(?)) AND i.cawangan_id = ? AND i.deleted_at IS NULL ORDER BY i.kod`)
        .bind(JSON.stringify(ids), caw(c, me)),
      c.env.DB.prepare(`SELECT item_id, kod FROM inventori_unit WHERE item_id IN (SELECT value FROM json_each(?))
        AND status != 'dilupus' ORDER BY length(kod), kod`).bind(JSON.stringify(ids)),
    ]);
    const unit = new Map<string, string[]>();
    for (const u of ru!.results as { item_id: string; kod: string }[]) unit.set(u.item_id, [...(unit.get(u.item_id) ?? []), u.kod]);
    const label: { kod: string; nama: string; kategori: string | null }[] = [];
    for (const i of ri!.results as { id: string; kod: string; nama: string; jenis: string; k_nama: string | null }[]) {
      const us = unit.get(i.id) ?? [];
      if (i.jenis === "berunit" && us.length) us.forEach((kod) => label.push({ kod, nama: i.nama, kategori: i.k_nama }));
      else label.push({ kod: i.kod, nama: i.nama, kategori: i.k_nama });
    }
    return c.json({ data: label });
  })

  /** Tukar status unit secara manual (penyelenggaraan, hilang, dilupus, kembali ke stor). */
  .patch("/unit/:unitId", urus, async (c) => {
    const me = penggunaWajib(c);
    const db = c.env.DB;
    const u = await db.prepare(
      `SELECT un.* FROM inventori_unit un JOIN inventori_item i ON i.id = un.item_id WHERE un.id = ? AND i.cawangan_id = ?`,
    ).bind(c.req.param("unitId"), caw(c, me)).first<BarisUnit>();
    if (!u) throw tidakJumpa();
    const d = sahkan(z.object({
      status: z.enum(STATUS_UNIT_MANUAL, { error: "Status tidak sah." }),
      catatan: teks(500, "Catatan terlalu panjang (maks 500 aksara).").nullish(),
    }), await badanJson(c));
    if (u.status === "dipinjam") throw konflik("Unit sedang dipinjam. Rekod pemulangan melalui pinjaman.");
    const masa = sekarang();
    const stmts = [
      penjaga(db, "(SELECT status FROM inventori_unit WHERE id = ?) = ?", u.id, u.status),
      db.prepare("UPDATE inventori_unit SET status = ?, catatan = ?, updated_at = ? WHERE id = ?")
        .bind(d.status, d.catatan ?? u.catatan, masa, u.id),
    ];
    if (d.status !== u.status) {
      stmts.push(
        pergerakanStmt(db, { item_id: u.item_id, unit_id: u.id, jenis: "status", dari: u.status, ke: d.status, catatan: d.catatan ?? null, user_id: me.id }, masa),
        auditStmt(db, me.id, "inventori.unit_status", "inventori_unit", u.id, { kod: u.kod, dari: u.status, ke: d.status }),
      );
    }
    await batchDijaga(db, stmts);
    const baru = await db.prepare("SELECT * FROM inventori_unit WHERE id = ?").bind(u.id).first<BarisUnit>();
    return c.json({ data: unitKeApi(baru!) });
  })

  .get("/:id", async (c) => {
    const me = penggunaWajib(c);
    const d = await butiranItem(c.env.DB, c.req.param("id"), caw(c, me), me);
    if (!d) throw tidakJumpa();
    return c.json({ data: d });
  })

  .get("/:id/sejarah", async (c) => {
    const me = penggunaWajib(c);
    const i = await item(c, c.req.param("id"), me);
    const r = await c.env.DB.prepare(
      `SELECT g.*, un.kod AS un_kod, us.name AS us_name FROM inventori_pergerakan g
       LEFT JOIN inventori_unit un ON un.id = g.unit_id LEFT JOIN users us ON us.id = g.user_id
       WHERE g.item_id = ? ORDER BY g.id DESC LIMIT 200`,
    ).bind(i.id).all<{
      id: number; jenis: string; unit_id: string | null; un_kod: string | null; kuantiti: number | null; dari: string | null;
      ke: string | null; catatan: string | null; pinjaman_id: string | null; user_id: string | null; us_name: string | null; created_at: string;
    }>();
    return c.json({
      data: r.results.map((g) => ({
        id: g.id,
        jenis: g.jenis,
        unit: g.unit_id ? { id: g.unit_id, kod: g.un_kod } : null,
        kuantiti: g.kuantiti,
        dari: g.dari,
        ke: g.ke,
        catatan: g.catatan,
        pinjamanId: g.pinjaman_id,
        oleh: g.user_id ? { id: g.user_id, name: g.us_name } : null,
        masa: iso(g.created_at),
      })),
    });
  })

  .get("/:id/gambar", async (c) => {
    const i = await item(c, c.req.param("id"), penggunaWajib(c));
    if (!i.gambar_key) throw tidakJumpa();
    return hidangFail(c.req.raw, c.env.BAHAN, i.gambar_key, { mime: mimeKey(i.gambar_key), cache: "private, max-age=86400" });
  })

  .get("/:id/thumbnail", async (c) => {
    const i = await item(c, c.req.param("id"), penggunaWajib(c));
    if (!i.thumbnail_key) throw tidakJumpa();
    return hidangFail(c.req.raw, c.env.BAHAN, i.thumbnail_key, { mime: mimeKey(i.thumbnail_key), cache: "private, max-age=86400" });
  })

  .put("/:id", urus, async (c) => {
    const me = penggunaWajib(c);
    const i = await item(c, c.req.param("id"), me);
    const { d, ada } = await sahItem(c, true);
    const sebelum: Record<string, unknown> = {
      nama: i.nama, kategori_inventori_id: i.kategori_inventori_id, lokasi_simpanan: i.lokasi_simpanan, nilai: i.nilai, keterangan: i.keterangan,
    };
    const baru: Record<string, unknown> = {};
    if (d.nama !== undefined) baru.nama = d.nama;
    if (d.kategoriId !== undefined) baru.kategori_inventori_id = d.kategoriId;
    if (ada("lokasiSimpanan")) baru.lokasi_simpanan = d.lokasiSimpanan ?? null;
    if (ada("nilai")) baru.nilai = duaTitik(d.nilai);
    if (ada("keterangan")) baru.keterangan = d.keterangan ?? null;
    const ubah = Object.fromEntries(Object.entries(baru).filter(([k, v]) => v !== sebelum[k]));
    if (Object.keys(ubah).length) {
      const kol = Object.keys(ubah);
      await c.env.DB.batch([
        c.env.DB.prepare(`UPDATE inventori_item SET ${kol.map((k) => `${k} = ?`).join(", ")}, updated_at = ? WHERE id = ?`)
          .bind(...Object.values(ubah), sekarang(), i.id),
        auditStmt(c.env.DB, me.id, "inventori.kemaskini", "inventori_item", i.id, {
          dari: Object.fromEntries(kol.map((k) => [k, sebelum[k]])), ke: ubah,
        }),
      ]);
    }
    return c.json({ data: await butiran(c, i.id, me) });
  })

  .delete("/:id", urus, async (c) => {
    const me = penggunaWajib(c);
    const i = await item(c, c.req.param("id"), me);
    const db = c.env.DB;
    if (await db.prepare("SELECT 1 FROM inventori_unit WHERE item_id = ? AND status = 'dipinjam' LIMIT 1").bind(i.id).first()) {
      throw konflik("Item ini sedang dipinjam.");
    }
    const masa = sekarang();
    await batchDijaga(db, [
      penjaga(db, "NOT EXISTS (SELECT 1 FROM inventori_unit WHERE item_id = ? AND status = 'dipinjam')", i.id),
      db.prepare("UPDATE inventori_item SET deleted_at = ?, updated_at = ? WHERE id = ?").bind(masa, masa, i.id),
      auditStmt(db, me.id, "inventori.padam", "inventori_item", i.id, { kod: i.kod, nama: i.nama }),
    ]);
    return c.json({ ok: true });
  })

  /** Tambah unit kepada item berunit. */
  .post("/:id/unit", urus, async (c) => {
    const me = penggunaWajib(c);
    const i = await item(c, c.req.param("id"), me);
    if (i.jenis !== "berunit") throw tidakSah("bilangan", "Item pukal tiada unit. Guna pelarasan stok.");
    const { bilangan } = sahkan(z.object({
      bilangan: intL("Bilangan unit diperlukan.").pipe(z.number().min(1, { error: "Sekurang-kurangnya 1 unit." })
        .max(INV.maksUnitSekali, { error: `Maksimum ${INV.maksUnitSekali} unit sekali.` })),
    }), await badanJson(c));
    const masa = sekarang();
    await c.env.DB.batch([
      ...tambahUnitStmts(c.env.DB, i.id, bilangan, me.id, "unit_tambah", masa),
      auditStmt(c.env.DB, me.id, "inventori.unit_tambah", "inventori_item", i.id, { bilangan }),
    ]);
    return c.json({ data: await butiran(c, i.id, me) });
  })

  /** Pelarasan stok item pukal (+ tambah stok, − rosak/hilang/terpakai). */
  .post("/:id/stok", urus, async (c) => {
    const me = penggunaWajib(c);
    const i = await item(c, c.req.param("id"), me);
    if (i.jenis !== "pukal") throw tidakSah("perubahan", "Hanya untuk item pukal.");
    const d = sahkan(z.object({
      perubahan: intL("Perubahan mesti nombor bulat.").pipe(z.number()
        .refine((n) => n !== 0, { error: "Perubahan tidak boleh 0." })
        .refine((n) => Math.abs(n) <= 100_000, { error: "Perubahan mesti antara -100000 dan 100000." })),
      catatan: z.string({ error: "Nyatakan sebab pelarasan." }).trim().min(1, { error: "Nyatakan sebab pelarasan." })
        .max(500, { error: "Catatan terlalu panjang (maks 500 aksara)." }),
    }), await badanJson(c));
    const baru = i.kuantiti + d.perubahan;
    if (baru < 0) throw tidakSah("perubahan", `Stok tidak mencukupi (ada ${i.kuantiti}).`);
    const db = c.env.DB;
    const masa = sekarang();
    await batchDijaga(db, [
      penjaga(db, "(SELECT kuantiti FROM inventori_item WHERE id = ?) = ?", i.id, i.kuantiti),
      db.prepare("UPDATE inventori_item SET kuantiti = ?, updated_at = ? WHERE id = ?").bind(baru, masa, i.id),
      pergerakanStmt(db, { item_id: i.id, jenis: "stok", kuantiti: d.perubahan, dari: String(i.kuantiti), ke: String(baru), catatan: d.catatan, user_id: me.id }, masa),
      auditStmt(db, me.id, "inventori.stok", "inventori_item", i.id, { dari: i.kuantiti, ke: baru, catatan: d.catatan }),
    ]);
    return c.json({ data: await butiran(c, i.id, me) });
  })

  /**
   * Gambar item. Pelayar mengecilkan gambar (maks 1600 px) & thumbnail (maks 480 px) — Workers tiada GD.
   * Multipart: `gambar` (wajib) + `thumbnail` (pilihan; jika tiada, gambar digunakan).
   */
  .post("/:id/gambar", urus, async (c) => {
    const me = penggunaWajib(c);
    const i = await item(c, c.req.param("id"), me);
    const had = INV.gambarHadMb * 1024 * 1024;
    if (Number(c.req.header("content-length") ?? "0") > had * 1.5) throw tidakSah("gambar", `Gambar melebihi ${INV.gambarHadMb} MB.`);
    let borang: FormData;
    try {
      borang = await c.req.formData();
    } catch {
      throw tidakSah("gambar", "Pilih gambar.");
    }
    const bait = async (k: string) => {
      const f = borang.get(k);
      return f && typeof f !== "string" ? new Uint8Array(await f.arrayBuffer()) : null;
    };
    const gambar = await bait("gambar");
    if (!gambar || !gambar.length) throw tidakSah("gambar", "Pilih gambar.");
    if (gambar.length > had) throw tidakSah("gambar", `Gambar melebihi ${INV.gambarHadMb} MB.`);
    const thumb = await bait("thumbnail");
    const mime = sniff(gambar.subarray(0, 64));
    const mimeT = thumb ? sniff(thumb.subarray(0, 64)) : mime;
    if (!INV.gambarMime.includes(mime) || !INV.gambarMime.includes(mimeT) || (thumb && thumb.length > had)) {
      throw tidakSah("gambar", "Format gambar tidak disokong (JPG, PNG atau WEBP sahaja).");
    }
    const saiz = gambar.length + (thumb?.length ?? 0);
    const penuh = await semakKuota(c.env, saiz - (i.gambar_saiz ?? 0));
    if (penuh) throw tidakSah("gambar", penuh);

    const ext = (m: string) => (m === "image/png" ? "png" : m === "image/webp" ? "webp" : "jpg");
    const base = `inventori/${i.id}/${ulid()}`;
    const key = `${base}.${ext(mime)}`;
    const keyT = thumb ? `${base}-thumb.${ext(mimeT)}` : key;
    await c.env.BAHAN.put(key, gambar, { httpMetadata: { contentType: mime } });
    if (thumb) await c.env.BAHAN.put(keyT, thumb, { httpMetadata: { contentType: mimeT } });
    await c.env.DB.batch([
      c.env.DB.prepare("UPDATE inventori_item SET gambar_key = ?, thumbnail_key = ?, gambar_saiz = ?, updated_at = ? WHERE id = ?")
        .bind(key, keyT, saiz, sekarang(), i.id),
      auditStmt(c.env.DB, me.id, "inventori.gambar", "inventori_item", i.id),
    ]);
    const lama = [...new Set([i.gambar_key, i.thumbnail_key].filter(Boolean) as string[])];
    if (lama.length) await c.env.BAHAN.delete(lama);
    return c.json({ data: await butiran(c, i.id, me) });
  })

  .delete("/:id/gambar", urus, async (c) => {
    const me = penggunaWajib(c);
    const i = await item(c, c.req.param("id"), me);
    const lama = [...new Set([i.gambar_key, i.thumbnail_key].filter(Boolean) as string[])];
    await c.env.DB.prepare("UPDATE inventori_item SET gambar_key = NULL, thumbnail_key = NULL, gambar_saiz = NULL, updated_at = ? WHERE id = ?")
      .bind(sekarang(), i.id).run();
    if (lama.length) await c.env.BAHAN.delete(lama);
    return c.json({ data: await butiran(c, i.id, me) });
  });
