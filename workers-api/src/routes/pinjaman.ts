import { Hono } from "hono";
import { z } from "zod";
import { kini, sekarang, ulid } from "../lib/asas";
import { auditStmt } from "../lib/audit";
import { cawanganDari, syaratLihat } from "../lib/event";
import { RalatHttp, badanJson, kueri, ralatSah, sahkan } from "../lib/http";
import {
  STATUS_KELUAR, STATUS_PINJAMAN, auditSqlStmt, batchDijaga, ketersediaan, penjaga, pergerakanStmt, senaraiSql, suka, urlGambar,
} from "../lib/inventori";
import type { AppEnv, Ctx, Pengguna } from "../lib/jenis";
import { hariMyt, iso } from "../lib/masa";
import { kepada, keputusanSemakan } from "../lib/notifikasi";
import {
  PILIH_PINJAMAN, barisKeApi, bolehBatal, bolehKeluar, bolehLihat, bolehPulang, bolehSemak, bolehSunting, butiranKeApi, lihatSemua,
  muatBaris, pinjamanKeApi, tertunggak, type BarisItemPinjaman, type BarisPinjaman,
} from "../lib/pinjaman";
import { intL, ralatZod } from "../lib/sah";
import { penggunaWajib, wajibLogin } from "../lib/sesi";

const HAL = 20;
const tidakJumpa = () => new RalatHttp(404, { error: "not_found", message: "Pinjaman tidak dijumpai." });
const dilarang = (message: string) => new RalatHttp(403, { error: "forbidden", message });
const tidakSah = (medan: string, mesej: string) => ralatSah({ [medan]: [mesej] });
const frontend = (c: Ctx) => String(c.env.FRONTEND_URL).replace(/\/$/, "");
const caw = (c: Ctx, me: Pengguna) => cawanganDari(me, c.env);
const hariIni = () => hariMyt(kini());

const TARIKH = /^\d{4}-\d{2}-\d{2}$/;
const tarikhSah = (s: string) => TARIKH.test(s) && new Date(`${s}T00:00:00Z`).toISOString().slice(0, 10) === s;
const tarikhY = (mesej: string) => z.string({ error: mesej }).refine(tarikhSah, { error: mesej });

async function muat(c: Ctx, id: string, me: Pengguna) {
  const p = await c.env.DB.prepare(`${PILIH_PINJAMAN} WHERE p.id = ? AND p.cawangan_id = ?`).bind(id, caw(c, me)).first<BarisPinjaman>();
  if (!p || !bolehLihat(p, me)) throw tidakJumpa();
  const baris = (await muatBaris(c.env.DB, [p.id])).get(p.id) ?? [];
  return { p, baris };
}

const balas = async (c: Ctx, id: string, me: Pengguna) => {
  const { p, baris } = await muat(c, id, me);
  return { data: butiranKeApi(p, baris, me) };
};

type Kekurangan = { itemId: string; diminta: number; tersedia: number; mesej: string };

async function kekurangan(
  db: D1Database, baris: { itemId: string; kuantiti: number }[], dari: string, hingga: string, kecualiId: string | null,
): Promise<Kekurangan[]> {
  const ids = baris.map((b) => b.itemId);
  const [ada, nama] = await Promise.all([
    ketersediaan(db, ids, dari, hingga, kecualiId),
    db.prepare("SELECT id, nama FROM inventori_item WHERE id IN (SELECT value FROM json_each(?))").bind(JSON.stringify(ids))
      .all<{ id: string; nama: string }>().then((r) => new Map(r.results.map((x) => [x.id, x.nama]))),
  ]);
  return baris.flatMap((b) => {
    const t = ada.get(b.itemId)?.tersedia ?? 0;
    return b.kuantiti > t
      ? [{ itemId: b.itemId, diminta: b.kuantiti, tersedia: t, mesej: `${nama.get(b.itemId)} (diminta ${b.kuantiti}, tersedia ${t})` }]
      : [];
  });
}

const mesejKurang = (k: Kekurangan[]) => `Tidak cukup barang untuk tarikh ini: ${k.map((x) => x.mesej).join("; ")}`;

// ── Borang permohonan (setara validated()) ───────────────────────────────────

const BORANG = z.object({
  eventId: z.string({ error: "Event tidak sah." }).nullish(),
  tujuan: z.string({ error: "Tujuan tidak sah." }).max(500, { error: "Tujuan terlalu panjang (maks 500 aksara)." }).nullish(),
  tarikhAmbil: tarikhY("Pilih tarikh ambil."),
  tarikhPulang: tarikhY("Pilih tarikh pulang."),
  catatan: z.string().max(2000, { error: "Catatan terlalu panjang (maks 2000 aksara)." }).nullish(),
  item: z.array(z.object({
    itemId: z.string({ error: "Item tidak sah." }).min(1, { error: "Item tidak sah." }),
    kuantiti: intL("Kuantiti mesti nombor bulat.").pipe(z.number().min(1, { error: "Kuantiti sekurang-kurangnya 1." })
      .max(100_000, { error: "Kuantiti terlalu besar." })),
  }), { error: "Pilih sekurang-kurangnya satu item." })
    .min(1, { error: "Pilih sekurang-kurangnya satu item." }).max(50, { error: "Maksimum 50 item sekali mohon." }),
});
type Borang = z.infer<typeof BORANG>;

async function sahBorang(c: Ctx, me: Pengguna, kecualiId: string | null): Promise<Borang> {
  const data = await badanJson(c);
  const r = BORANG.safeParse(data);
  const err: Record<string, string[]> = r.success ? {} : ralatZod(r.error);
  const d = (r.success ? r.data : {}) as Partial<Borang>;
  if (!data.eventId && !data.tujuan && !err.tujuan) err.tujuan = ["Pilih event atau nyatakan tujuan pinjaman."];
  if (d.tarikhAmbil && d.tarikhAmbil < hariIni()) err.tarikhAmbil = ["Tarikh ambil tidak boleh sebelum hari ini."];
  if (d.tarikhAmbil && d.tarikhPulang && d.tarikhPulang < d.tarikhAmbil) {
    err.tarikhPulang = ["Tarikh pulang mesti sama atau selepas tarikh ambil."];
  }
  const dilihat = new Set<string>();
  (d.item ?? []).forEach((b, i) => {
    if (dilihat.has(b.itemId)) err[`item.${i}.itemId`] = ["Item yang sama dipilih dua kali."];
    dilihat.add(b.itemId);
  });
  if (Object.keys(err).length) throw ralatSah(err);

  const db = c.env.DB;
  const cw = caw(c, me);
  if (d.eventId) {
    const [sql, nilai] = syaratLihat(me);
    const e = await db.prepare(`SELECT e.status FROM events e WHERE e.id = ? AND e.cawangan_id = ? AND ${sql}`)
      .bind(d.eventId, cw, ...nilai).first<{ status: string }>();
    if (!e || !["cadangan", "diluluskan"].includes(e.status)) throw tidakSah("eventId", "Event tidak sah (mesti cadangan atau diluluskan).");
  }
  const ids = d.item!.map((b) => b.itemId);
  const ada = await db.prepare(
    "SELECT count(*) AS n FROM inventori_item WHERE id IN (SELECT value FROM json_each(?)) AND cawangan_id = ? AND deleted_at IS NULL",
  ).bind(JSON.stringify(ids), cw).first<{ n: number }>();
  if (ada!.n !== ids.length) throw tidakSah("item", "Ada item yang tidak wujud.");
  const kurang = await kekurangan(db, d.item!, d.tarikhAmbil!, d.tarikhPulang!, kecualiId);
  if (kurang.length) {
    throw new RalatHttp(422, {
      error: "tidak_tersedia", message: mesejKurang(kurang), errors: { item: kurang.map((k) => k.mesej) }, kekurangan: kurang,
    });
  }
  return d as Borang;
}

const barisStmts = (db: D1Database, pinjamanId: string, item: Borang["item"]) =>
  item.map((b) => db.prepare("INSERT INTO pinjaman_item (pinjaman_id, item_id, kuantiti) VALUES (?, ?, ?)").bind(pinjamanId, b.itemId, b.kuantiti));

async function maklumKeputusan(c: Ctx, p: BarisPinjaman, lulus: boolean, sebab: string | null, me: Pengguna) {
  const tajuk = `${p.kod} (${p.e_nama ?? p.tujuan})`;
  await kepada(c.env.DB, [{ id: p.pemohon_id, status: p.u_status }],
    keputusanSemakan(frontend(c), "pinjaman", tajuk, lulus, sebab, `/pinjaman/${p.id}`, me.name), me.id);
}

/** Tolak (Penyelaras) atau batal (pemohon/Penyelaras). */
async function tutup(c: Ctx, ke: "ditolak" | "dibatalkan") {
  const me = penggunaWajib(c);
  const { p } = await muat(c, c.req.param("id")!, me);
  const tolak = ke === "ditolak";
  if (!(tolak ? bolehSemak(p, me) : bolehBatal(p, me))) {
    throw dilarang(tolak ? "Hanya Penyelaras boleh menolak permohonan yang sedang dimohon." : "Pinjaman ini tidak boleh dibatalkan.");
  }
  const sebabS = z.string({ error: "Nyatakan sebab." }).max(1000, { error: "Sebab terlalu panjang (maks 1000 aksara)." });
  const { sebab } = sahkan(z.object({ sebab: tolak ? sebabS.trim().min(1, { error: "Nyatakan sebab." }) : sebabS.nullish() }), await badanJson(c));
  const db = c.env.DB;
  const masa = sekarang();
  await batchDijaga(db, [
    penjaga(db, "(SELECT status FROM pinjaman WHERE id = ?) = ?", p.id, p.status),
    db.prepare(`UPDATE pinjaman SET status = ?, sebab = ?, updated_at = ?${tolak ? ", disemak_oleh = ?, disemak_pada = ?" : ""} WHERE id = ?`)
      .bind(ke, sebab ?? null, masa, ...(tolak ? [me.id, masa] : []), p.id),
    auditStmt(db, me.id, tolak ? "pinjaman.tolak" : "pinjaman.batal", "pinjaman", p.id, { kod: p.kod, sebab: sebab ?? null }),
  ]);
  if (tolak) await maklumKeputusan(c, p, false, sebab ?? null, me);
  return c.json(await balas(c, p.id, me));
}

const KELUAR = z.object({
  unitIds: z.array(z.string({ error: "Unit tidak sah." }), { error: "Senarai unit tidak sah." }).max(500, { error: "Maksimum 500 unit sekali." }),
  pukal: z.array(z.object({
    barisId: intL("Baris tidak sah."),
    kuantiti: intL("Kuantiti mesti nombor bulat.").pipe(z.number().min(0, { error: "Kuantiti tidak boleh negatif." })),
  }), { error: "Senarai pukal tidak sah." }),
}).superRefine((d, ctx) => {
  const s = new Set<string>();
  d.unitIds.forEach((u, i) => {
    if (s.has(u)) ctx.addIssue({ code: "custom", path: ["unitIds", i], message: "Unit yang sama diimbas dua kali." });
    s.add(u);
  });
});

const PULANG = z.object({
  unit: z.array(z.object({
    unitId: z.string({ error: "Unit tidak sah." }),
    keadaan: z.enum(["baik", "rosak", "hilang"], { error: "Keadaan mesti baik, rosak atau hilang." }),
    catatan: z.string().max(500, { error: "Catatan terlalu panjang (maks 500 aksara)." }).nullish(),
  }), { error: "Senarai unit tidak sah." }),
  pukal: z.array(z.object({
    barisId: intL("Baris tidak sah."),
    kuantiti: intL("Kuantiti mesti nombor bulat.").pipe(z.number().min(0, { error: "Kuantiti tidak boleh negatif." })),
    catatan: z.string().max(500, { error: "Catatan terlalu panjang (maks 500 aksara)." }).nullish(),
  }), { error: "Senarai pukal tidak sah." }),
}).superRefine((d, ctx) => {
  const s = new Set<string>();
  d.unit.forEach((u, i) => {
    if (s.has(u.unitId)) ctx.addIssue({ code: "custom", path: ["unit", i, "unitId"], message: "Unit yang sama dipilih dua kali." });
    s.add(u.unitId);
  });
});

const PAPARAN = ["saya", "semua", "semakan", "keluarkan", "aktif"] as const;

// ── Laluan ───────────────────────────────────────────────────────────────────

export const laluanPinjaman = new Hono<AppEnv>()
  .use(wajibLogin())

  .get("/", async (c) => {
    const me = penggunaWajib(c);
    const f = sahkan(z.object({
      paparan: z.enum(PAPARAN, { error: "Paparan tidak sah." }).nullish(),
      status: z.enum(STATUS_PINJAMAN, { error: "Status tidak sah." }).nullish(),
      eventId: z.string().nullish(),
      q: z.string().max(100).nullish(),
      page: intL().pipe(z.number().min(1)).nullish(),
    }), kueri(c));
    const paparan = f.paparan ?? "saya";
    const syarat = ["p.cawangan_id = ?"];
    const nilai: unknown[] = [caw(c, me)];
    if (!lihatSemua(me) || paparan === "saya") syarat.push("p.pemohon_id = ?"), nilai.push(me.id);
    if (paparan === "semakan") syarat.push("p.status = 'dimohon'");
    if (paparan === "keluarkan") syarat.push("p.status = 'diluluskan'");
    if (paparan === "aktif") syarat.push(`p.status IN (${senaraiSql(STATUS_KELUAR)})`);
    if (f.status) syarat.push("p.status = ?"), nilai.push(f.status);
    if (f.eventId) syarat.push("p.event_id = ?"), nilai.push(f.eventId);
    if (f.q) {
      const s = (kol: string) => `${kol} LIKE ? ESCAPE '\\'`;
      syarat.push(`(${s("p.kod")} OR ${s("p.tujuan")} OR ${s("u.name")} OR ${s("e.nama")})`);
      nilai.push(...Array(4).fill(suka(f.q)));
    }
    const page = f.page ?? 1;
    const where = syarat.join(" AND ");
    const susun = ["semakan", "keluarkan", "aktif"].includes(paparan) ? "p.tarikh_ambil, p.kod" : "p.created_at DESC, p.id DESC";
    const db = c.env.DB;
    const [rk, rd] = await db.batch([
      db.prepare(`SELECT count(*) AS n FROM pinjaman p JOIN users u ON u.id = p.pemohon_id LEFT JOIN events e ON e.id = p.event_id
        WHERE ${where}`).bind(...nilai),
      db.prepare(`${PILIH_PINJAMAN} WHERE ${where} ORDER BY ${susun} LIMIT ? OFFSET ?`).bind(...nilai, HAL, (page - 1) * HAL),
    ]);
    return c.json({
      data: (rd!.results as BarisPinjaman[]).map(pinjamanKeApi),
      page,
      pageSize: HAL,
      total: (rk!.results[0] as { n: number }).n,
    });
  })

  /** Item stor dengan ketersediaan bagi julat tarikh (untuk borang permohonan). */
  .get("/ketersediaan", async (c) => {
    const me = penggunaWajib(c);
    const f = sahkan(z.object({
      dari: tarikhY("Pilih tarikh ambil."),
      hingga: tarikhY("Pilih tarikh pulang."),
      q: z.string().max(100).nullish(),
      kecualiId: z.string().nullish(),
    }).refine((x) => x.hingga >= x.dari, { path: ["hingga"], error: "Tarikh pulang mesti selepas tarikh ambil." }), kueri(c));
    const s = (kol: string) => `${kol} LIKE ? ESCAPE '\\'`;
    const items = (await c.env.DB.prepare(
      `SELECT i.id, i.kod, i.nama, i.jenis, i.kategori_inventori_id, i.thumbnail_key, k.nama AS k_nama
       FROM inventori_item i LEFT JOIN kategori_inventori k ON k.id = i.kategori_inventori_id
       WHERE i.cawangan_id = ? AND i.deleted_at IS NULL ${f.q ? `AND (${s("i.nama")} OR ${s("i.kod")})` : ""}
       ORDER BY i.nama COLLATE NOCASE LIMIT 100`,
    ).bind(caw(c, me), ...(f.q ? [suka(f.q), suka(f.q)] : [])).all<{
      id: string; kod: string; nama: string; jenis: string; kategori_inventori_id: number; thumbnail_key: string | null; k_nama: string | null;
    }>()).results;
    const ada = await ketersediaan(c.env.DB, items.map((i) => i.id), f.dari, f.hingga, f.kecualiId ?? null);
    return c.json({
      data: items.map((i) => ({
        id: i.id,
        kod: i.kod,
        nama: i.nama,
        jenis: i.jenis,
        kategori: i.k_nama !== null ? { id: i.kategori_inventori_id, nama: i.k_nama } : null,
        thumbnailUrl: urlGambar(i.id, i.thumbnail_key, "thumbnail"),
        ...ada.get(i.id)!,
      })),
    });
  })

  /** Papan "Item Bergerak Semasa": pinjaman yang barangnya masih di luar stor. */
  .get("/bergerak", async (c) => {
    const me = penggunaWajib(c);
    const rows = (await c.env.DB.prepare(
      `${PILIH_PINJAMAN} WHERE p.cawangan_id = ? AND p.status IN (${senaraiSql(STATUS_KELUAR)}) ORDER BY p.tarikh_pulang, p.kod`,
    ).bind(caw(c, me)).all<BarisPinjaman>()).results;
    const baris = await muatBaris(c.env.DB, rows.map((p) => p.id));
    return c.json({
      data: rows.map((p) => ({
        ...pinjamanKeApi(p),
        baris: (baris.get(p.id) ?? []).filter(tertunggak).map(barisKeApi),
        dikeluarkanPada: iso(p.dikeluarkan_pada),
      })),
    });
  })

  /** Pinjaman aktif bagi unit yang diimbas (aliran pemulangan). */
  .get("/unit/:unitId", async (c) => {
    const me = penggunaWajib(c);
    const p = await c.env.DB.prepare(
      `SELECT p.id, p.kod, p.pemohon_id, p.status, p.cawangan_id FROM pinjaman_unit pu
       JOIN pinjaman_item pi ON pi.id = pu.pinjaman_item_id JOIN pinjaman p ON p.id = pi.pinjaman_id
       WHERE pu.unit_id = ? AND pu.pulang_pada IS NULL ORDER BY pu.id DESC LIMIT 1`,
    ).bind(c.req.param("unitId")).first<{ id: string; kod: string; pemohon_id: string; status: string; cawangan_id: string }>();
    if (!p || p.cawangan_id !== caw(c, me) || !bolehLihat(p, me)) {
      throw new RalatHttp(404, { error: "not_found", message: "Unit ini tiada dalam pinjaman aktif." });
    }
    return c.json({ data: { id: p.id, kod: p.kod } });
  })

  .get("/:id", async (c) => c.json(await balas(c, c.req.param("id"), penggunaWajib(c))))

  .post("/", async (c) => {
    const me = penggunaWajib(c);
    const d = await sahBorang(c, me, null);
    const db = c.env.DB;
    const id = ulid();
    const masa = sekarang();
    const tahun = hariIni().slice(0, 4);
    const cw = caw(c, me);
    await db.batch([
      db.prepare(
        `INSERT INTO pinjaman (id, cawangan_id, kod, pemohon_id, event_id, tujuan, tarikh_ambil, tarikh_pulang, catatan, status, created_at, updated_at)
         VALUES (?1, ?2, (SELECT 'PJ-' || ?3 || '-' || printf('%04d', COALESCE(MAX(CAST(substr(kod, 9) AS INTEGER)), 0) + 1)
           FROM pinjaman WHERE cawangan_id = ?2 AND kod LIKE 'PJ-' || ?3 || '-%'), ?4, ?5, ?6, ?7, ?8, ?9, 'dimohon', ?10, ?10)`,
      ).bind(id, cw, tahun, me.id, d.eventId || null, d.tujuan || null, d.tarikhAmbil, d.tarikhPulang, d.catatan ?? null, masa),
      ...barisStmts(db, id, d.item),
      auditSqlStmt(db, me.id, "pinjaman.mohon", "pinjaman", "pinjaman", id, "json_object('kod', kod)", masa),
    ]);
    return c.json(await balas(c, id, me), 201);
  })

  .put("/:id", async (c) => {
    const me = penggunaWajib(c);
    const { p } = await muat(c, c.req.param("id"), me);
    if (!bolehSunting(p, me)) throw dilarang("Permohonan ini tidak boleh diubah lagi.");
    const d = await sahBorang(c, me, p.id);
    const hantarSemula = p.status === "ditolak";
    const db = c.env.DB;
    await batchDijaga(db, [
      penjaga(db, "(SELECT status FROM pinjaman WHERE id = ?) = ?", p.id, p.status),
      db.prepare(
        `UPDATE pinjaman SET event_id = ?, tujuan = ?, tarikh_ambil = ?, tarikh_pulang = ?, catatan = ?, status = 'dimohon', updated_at = ?
         ${hantarSemula ? ", sebab = NULL, disemak_oleh = NULL, disemak_pada = NULL" : ""} WHERE id = ?`,
      ).bind(d.eventId || null, d.tujuan || null, d.tarikhAmbil, d.tarikhPulang, d.catatan ?? null, sekarang(), p.id),
      db.prepare("DELETE FROM pinjaman_item WHERE pinjaman_id = ?").bind(p.id),
      ...barisStmts(db, p.id, d.item),
      auditStmt(db, me.id, hantarSemula ? "pinjaman.hantar_semula" : "pinjaman.kemaskini", "pinjaman", p.id),
    ]);
    return c.json(await balas(c, p.id, me));
  })

  .post("/:id/lulus", async (c) => {
    const me = penggunaWajib(c);
    const { p, baris } = await muat(c, c.req.param("id"), me);
    if (!bolehSemak(p, me)) throw dilarang("Hanya Penyelaras boleh meluluskan permohonan yang sedang dimohon.");
    const db = c.env.DB;
    // Kunci optimistik: dua kelulusan serentak tidak boleh menempah unit yang sama.
    const kunci = `tempah:${p.cawangan_id}`;
    const versi = (await db.prepare("SELECT n FROM versi WHERE kunci = ?").bind(kunci).first<{ n: number }>())?.n ?? 0;
    const kurang = await kekurangan(db, baris.map((b) => ({ itemId: b.item_id, kuantiti: b.kuantiti })), p.tarikh_ambil, p.tarikh_pulang, p.id);
    if (kurang.length) {
      throw new RalatHttp(409, { error: "tidak_tersedia", message: mesejKurang(kurang), kekurangan: kurang });
    }
    const masa = sekarang();
    await batchDijaga(db, [
      penjaga(db, "COALESCE((SELECT n FROM versi WHERE kunci = ?), 0) = ?", kunci, versi),
      penjaga(db, "(SELECT status FROM pinjaman WHERE id = ?) = 'dimohon'", p.id),
      db.prepare("INSERT INTO versi (kunci, n) VALUES (?, 1) ON CONFLICT (kunci) DO UPDATE SET n = n + 1").bind(kunci),
      db.prepare("UPDATE pinjaman SET status = 'diluluskan', disemak_oleh = ?, disemak_pada = ?, updated_at = ? WHERE id = ?")
        .bind(me.id, masa, masa, p.id),
      auditStmt(db, me.id, "pinjaman.lulus", "pinjaman", p.id, { kod: p.kod }),
    ]);
    await maklumKeputusan(c, p, true, null, me);
    return c.json(await balas(c, p.id, me));
  })

  .post("/:id/tolak", (c) => tutup(c, "ditolak"))
  .post("/:id/batal", (c) => tutup(c, "dibatalkan"))

  /** Pengurus Stor keluarkan barang: unit dikenal pasti dengan imbasan QR; pukal ikut kuantiti. */
  .post("/:id/keluar", async (c) => {
    const me = penggunaWajib(c);
    const { p, baris } = await muat(c, c.req.param("id"), me);
    if (!bolehKeluar(p, me)) throw dilarang("Hanya Pengurus Stor boleh mengeluarkan barang bagi pinjaman yang diluluskan.");
    const d = sahkan(KELUAR, await badanJson(c));
    const db = c.env.DB;
    const units = new Map((await db.prepare(
      "SELECT id, kod, item_id, status FROM inventori_unit WHERE id IN (SELECT value FROM json_each(?))",
    ).bind(JSON.stringify(d.unitIds)).all<{ id: string; kod: string; item_id: string; status: string }>()).results.map((u) => [u.id, u]));
    const ikutItem = new Map(baris.map((b) => [b.item_id, b]));
    const ralat: string[] = [];
    const perBaris = new Map<number, { id: string; kod: string; item_id: string }[]>();
    for (const uid of d.unitIds) {
      const u = units.get(uid);
      const b = u ? ikutItem.get(u.item_id) : undefined;
      if (!u || !b) {
        ralat.push(`${u?.kod ?? "Unit"} bukan sebahagian daripada pinjaman ini.`);
        continue;
      }
      if (u.status !== "dalam_stor") {
        ralat.push(`${u.kod} tidak berada dalam stor (status: ${u.status}).`);
        continue;
      }
      perBaris.set(b.id, [...(perBaris.get(b.id) ?? []), u]);
    }
    for (const [bid, us] of perBaris) {
      const b = baris.find((x) => x.id === bid)!;
      if (us.length > b.kuantiti) ralat.push(`${b.i_nama}: diminta ${b.kuantiti}, diimbas ${us.length}.`);
    }
    const pukal = new Map(d.pukal.map((r) => [r.barisId, r]));
    for (const [bid, r] of pukal) {
      const b = baris.find((x) => x.id === bid);
      if (!b || b.i_jenis !== "pukal") {
        ralat.push("Baris pukal tidak sah.");
        continue;
      }
      if (r.kuantiti > b.kuantiti) ralat.push(`${b.i_nama}: melebihi kuantiti diminta (${b.kuantiti}).`);
      else if (r.kuantiti > b.i_kuantiti) ralat.push(`${b.i_nama}: stok dalam stor hanya ${b.i_kuantiti}.`);
    }
    const jumlahPukal = [...pukal.values()].reduce((n, r) => n + r.kuantiti, 0);
    if (!ralat.length && d.unitIds.length + jumlahPukal === 0) ralat.push("Tiada barang diimbas atau dipilih.");
    if (ralat.length) throw new RalatHttp(422, { message: ralat[0], errors: { keluar: ralat } });

    const masa = sekarang();
    const stmts = [penjaga(db, "(SELECT status FROM pinjaman WHERE id = ?) = 'diluluskan'", p.id)];
    if (d.unitIds.length) {
      stmts.push(penjaga(db, "(SELECT count(*) FROM inventori_unit WHERE id IN (SELECT value FROM json_each(?)) AND status = 'dalam_stor') = ?",
        JSON.stringify(d.unitIds), d.unitIds.length));
    }
    for (const [bid, us] of perBaris) {
      for (const u of us) {
        stmts.push(
          db.prepare("INSERT INTO pinjaman_unit (pinjaman_item_id, unit_id, keluar_pada) VALUES (?, ?, ?)").bind(bid, u.id, masa),
          db.prepare("UPDATE inventori_unit SET status = 'dipinjam', updated_at = ? WHERE id = ?").bind(masa, u.id),
          pergerakanStmt(db, { item_id: u.item_id, unit_id: u.id, jenis: "keluar", dari: "dalam_stor", ke: "dipinjam", pinjaman_id: p.id, user_id: me.id, catatan: p.kod }, masa),
        );
      }
    }
    for (const [bid, r] of pukal) {
      if (r.kuantiti === 0) continue;
      const b = baris.find((x) => x.id === bid)!;
      stmts.push(
        db.prepare("UPDATE pinjaman_item SET kuantiti_keluar = ? WHERE id = ?").bind(r.kuantiti, bid),
        // CHECK (kuantiti >= 0) menghalang stok negatif jika stok berubah serentak → 409.
        db.prepare("UPDATE inventori_item SET kuantiti = kuantiti - ?, updated_at = ? WHERE id = ?").bind(r.kuantiti, masa, b.item_id),
        pergerakanStmt(db, { item_id: b.item_id, jenis: "keluar", kuantiti: -r.kuantiti, pinjaman_id: p.id, user_id: me.id, catatan: p.kod }, masa),
      );
    }
    stmts.push(
      db.prepare("UPDATE pinjaman SET status = 'dikeluarkan', dikeluarkan_oleh = ?, dikeluarkan_pada = ?, updated_at = ? WHERE id = ?")
        .bind(me.id, masa, masa, p.id),
      auditStmt(db, me.id, "pinjaman.keluar", "pinjaman", p.id, { kod: p.kod, unit: d.unitIds.length, pukal: jumlahPukal }),
    );
    await batchDijaga(db, stmts);
    return c.json(await balas(c, p.id, me));
  })

  /** Rekod pemulangan (boleh berperingkat). */
  .post("/:id/pulang", async (c) => {
    const me = penggunaWajib(c);
    const { p, baris } = await muat(c, c.req.param("id"), me);
    if (!bolehPulang(p, me)) throw dilarang("Hanya Pengurus Stor boleh merekod pemulangan.");
    const d = sahkan(PULANG, await badanJson(c));
    const db = c.env.DB;
    const terbuka = new Map<string, { pu: BarisItemPinjaman["units"][number]; b: BarisItemPinjaman }>();
    for (const b of baris) for (const pu of b.units) if (pu.pulang_pada === null) terbuka.set(pu.unit_id, { pu, b });

    const ralat: string[] = [];
    const tiada = d.unit.filter((r) => !terbuka.has(r.unitId)).map((r) => r.unitId);
    if (tiada.length) {
      const kod = new Map((await db.prepare(
        `SELECT un.id, un.kod FROM inventori_unit un JOIN inventori_item i ON i.id = un.item_id
         WHERE un.id IN (SELECT value FROM json_each(?)) AND i.cawangan_id = ?`,
      ).bind(JSON.stringify(tiada), p.cawangan_id).all<{ id: string; kod: string }>()).results.map((x) => [x.id, x.kod]));
      for (const id of tiada) ralat.push(`${`Unit ${kod.get(id) ?? ""}`.trim()} tiada dalam senarai barang yang belum dipulangkan.`);
    }
    for (const r of d.pukal) {
      const b = baris.find((x) => x.id === r.barisId);
      if (!b || b.i_jenis !== "pukal" || b.selesai || b.kuantiti_keluar === 0) ralat.push("Baris pukal tidak sah atau sudah dipulangkan.");
      else if (r.kuantiti > b.kuantiti_keluar) ralat.push(`${b.i_nama}: dipulangkan melebihi yang dikeluarkan (${b.kuantiti_keluar}).`);
    }
    if (!ralat.length && !d.unit.length && !d.pukal.length) ralat.push("Tiada barang dipilih untuk dipulangkan.");
    if (ralat.length) throw new RalatHttp(422, { message: ralat[0], errors: { pulang: ralat } });

    const masa = sekarang();
    const stmts = [penjaga(db, `(SELECT status FROM pinjaman WHERE id = ?) IN (${senaraiSql(STATUS_KELUAR)})`, p.id)];
    if (d.unit.length) {
      const puIds = d.unit.map((r) => terbuka.get(r.unitId)!.pu.id);
      stmts.push(penjaga(db, "(SELECT count(*) FROM pinjaman_unit WHERE id IN (SELECT value FROM json_each(?)) AND pulang_pada IS NULL) = ?",
        JSON.stringify(puIds), puIds.length));
    }
    if (d.pukal.length) {
      const bIds = [...new Set(d.pukal.map((r) => r.barisId))];
      stmts.push(penjaga(db, "(SELECT count(*) FROM pinjaman_item WHERE id IN (SELECT value FROM json_each(?)) AND selesai = 0) = ?",
        JSON.stringify(bIds), bIds.length));
    }
    const dipulang = new Set<string>();
    for (const r of d.unit) {
      const { pu } = terbuka.get(r.unitId)!;
      const ke = r.keadaan === "rosak" ? "penyelenggaraan" : r.keadaan === "hilang" ? "hilang" : "dalam_stor";
      const catatan = r.catatan ?? null;
      dipulang.add(r.unitId);
      stmts.push(
        db.prepare("UPDATE pinjaman_unit SET pulang_pada = ?, keadaan_pulang = ?, catatan = ?, dipulangkan_kepada = ? WHERE id = ?")
          .bind(masa, r.keadaan, catatan, me.id, pu.id),
        db.prepare("UPDATE inventori_unit SET status = ?, catatan = ?, updated_at = ? WHERE id = ?")
          .bind(ke, r.keadaan === "baik" ? pu.un_catatan : (catatan ?? pu.un_catatan), masa, r.unitId),
        pergerakanStmt(db, {
          item_id: pu.un_item, unit_id: r.unitId, jenis: "pulang", dari: "dipinjam", ke, pinjaman_id: p.id, user_id: me.id,
          catatan: `${p.kod}${r.keadaan !== "baik" ? ` · ${r.keadaan}` : ""}${catatan ? `: ${catatan}` : ""}`.trim(),
        }, masa),
      );
    }
    const pukalSiap = new Set<number>();
    for (const r of d.pukal) {
      const b = baris.find((x) => x.id === r.barisId)!;
      const guna = b.kuantiti_keluar - r.kuantiti;
      pukalSiap.add(b.id);
      stmts.push(db.prepare("UPDATE pinjaman_item SET kuantiti_pulang = ?, selesai = 1, catatan_pulang = ? WHERE id = ?")
        .bind(r.kuantiti, r.catatan ?? null, b.id));
      if (r.kuantiti > 0) {
        stmts.push(db.prepare("UPDATE inventori_item SET kuantiti = kuantiti + ?, updated_at = ? WHERE id = ?").bind(r.kuantiti, masa, b.item_id));
      }
      stmts.push(pergerakanStmt(db, {
        item_id: b.item_id, jenis: "pulang", kuantiti: r.kuantiti, pinjaman_id: p.id, user_id: me.id,
        catatan: `${p.kod}${guna > 0 ? ` · ${guna} tidak dipulangkan (terpakai/hilang)` : ""}${r.catatan ? `: ${r.catatan}` : ""}`,
      }, masa));
    }
    const selesai = baris.every((b) => b.i_jenis === "pukal"
      ? !(b.kuantiti_keluar > 0 && !b.selesai && !pukalSiap.has(b.id))
      : !b.units.some((u) => u.pulang_pada === null && !dipulang.has(u.unit_id)));
    if (selesai) {
      stmts.push(db.prepare("UPDATE pinjaman SET status = 'dipulangkan', dipulangkan_pada = ?, updated_at = ? WHERE id = ?").bind(masa, masa, p.id));
    } else {
      stmts.push(db.prepare("UPDATE pinjaman SET updated_at = ? WHERE id = ?").bind(masa, p.id));
    }
    stmts.push(auditStmt(db, me.id, "pinjaman.pulang", "pinjaman", p.id, { kod: p.kod, unit: d.unit.length, selesai }));
    await batchDijaga(db, stmts);
    return c.json(await balas(c, p.id, me));
  });
