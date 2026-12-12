import { Hono } from "hono";
import { z } from "zod";
import { sekarang } from "../lib/asas";
import { auditStmt } from "../lib/audit";
import { cawanganDari, penyelaras } from "../lib/event";
import { RalatHttp, badanJson, kueri, ralatSah, sahkan } from "../lib/http";
import type { AppEnv, Ctx, Pengguna } from "../lib/jenis";
import { intL, ralatZod } from "../lib/sah";
import { penggunaWajib, peranan, wajibLogin } from "../lib/sesi";
import {
  FORMULA_SKU, LABEL_FORMULA, PILIH_PETUNJUK, baris, bulanan, pegawaiCawangan, petunjukKeApi, sasaran, senaraiPetunjuk,
  tahunKini, untukEvent, type BarisPetunjuk,
} from "../lib/sku";
import { JENIS_BAHAN } from "../lib/storan";
import { eksportSku } from "./statistik";

/** SKU (setara SkuController): pegawai lihat sendiri; Penyelaras/Superadmin lihat semua, urus petunjuk & sasaran. */

const urus = peranan("penyelaras", "superadmin");
const caw = (c: Ctx, me: Pengguna) => cawanganDari(me, c.env);
const tahunL = intL("Tahun tidak sah.").pipe(z.number().min(2020, { error: "Tahun tidak sah." }).max(2100, { error: "Tahun tidak sah." }));

function tahunDari(c: Ctx) {
  return sahkan(z.object({ tahun: tahunL.nullish() }), { tahun: kueri(c).tahun }).tahun ?? tahunKini();
}

async function grid(c: Ctx, me: Pengguna, tahun: number) {
  const cawangan = caw(c, me);
  const [petunjuk, pegawai] = await Promise.all([senaraiPetunjuk(c.env.DB, cawangan), pegawaiCawangan(c.env.DB, cawangan)]);
  const s = await sasaran(c.env.DB, petunjuk.map((p) => p.id), tahun);
  const lalai: Record<string, number> = {};
  const khusus: Record<string, Record<string, number>> = {};
  for (const [pid, ikut] of s) {
    for (const [uid, n] of ikut) {
      if (uid === "*") lalai[String(pid)] = n;
      else (khusus[uid] ??= {})[String(pid)] = n;
    }
  }
  return { tahun, petunjuk: petunjuk.map(petunjukKeApi), pegawai, lalai, khusus };
}

const boolL = z.union([z.boolean(), z.literal(0), z.literal(1), z.literal("0"), z.literal("1")], { error: "Nilai aktif tidak sah." })
  .transform((v) => v === true || v === 1 || v === "1");

async function sahPetunjuk(c: Ctx, cawangan: string, kecualiId: number | null) {
  const d = sahkan(z.object({
    kod: z.string({ error: "Isi kod petunjuk." }).trim().min(1, { error: "Isi kod petunjuk." }).max(20, { error: "Kod maksimum 20 aksara." }),
    nama: z.string({ error: "Isi nama petunjuk." }).trim().min(1, { error: "Isi nama petunjuk." }).max(200, { error: "Nama terlalu panjang." }),
    formula: z.enum(FORMULA_SKU, { error: "Formula tidak sah." }),
    jenisEventId: intL("Jenis event tidak sah.").nullish(),
    jenisBahan: z.enum(JENIS_BAHAN, { error: "Jenis bahan tidak sah." }).nullish(),
    susunan: intL("Susunan tidak sah.").pipe(z.number().min(0).max(999)).nullish(),
    aktif: boolL.optional(),
  }), await badanJson(c));
  const [ganda, jenis] = await c.env.DB.batch<{ ada: number }>([
    c.env.DB.prepare("SELECT 1 AS ada FROM sku_petunjuk WHERE cawangan_id = ? AND kod = ? AND id IS NOT ?").bind(cawangan, d.kod, kecualiId),
    c.env.DB.prepare("SELECT 1 AS ada FROM jenis_event WHERE id = ?").bind(d.jenisEventId ?? -1),
  ]);
  const errors: Record<string, string[]> = {};
  if (ganda!.results.length) errors.kod = ["Kod petunjuk sudah digunakan."];
  if (d.jenisEventId != null && !jenis!.results.length) errors.jenisEventId = ["Jenis event tidak sah."];
  if (Object.keys(errors).length) throw ralatSah(errors);
  return {
    ...d,
    // penapis hanya bermakna untuk formula berkaitan
    jenisEventId: untukEvent(d.formula) ? (d.jenisEventId ?? null) : null,
    jenisBahan: d.formula === "bahan_dihasilkan" ? (d.jenisBahan ?? null) : null,
    aktif: d.aktif ?? true,
  };
}

const satu = async (db: D1Database, id: number | bigint) =>
  (await db.prepare(`${PILIH_PETUNJUK} WHERE p.id = ?`).bind(id).first<BarisPetunjuk>())!;

export const laluanSku = new Hono<AppEnv>()
  .use(wajibLogin())

  /** Pencapaian seorang pegawai (diri sendiri, atau sesiapa bagi Penyelaras/Superadmin). */
  .get("/", async (c) => {
    const me = penggunaWajib(c);
    const f = sahkan(z.object({ tahun: tahunL.nullish(), userId: z.string().nullish() }), kueri(c));
    const tahun = f.tahun ?? tahunKini();
    const cawangan = caw(c, me);
    let user = { id: me.id, name: me.name, jawatan: me.jawatan ?? null };
    if ((f.userId ?? me.id) !== me.id) {
      if (!penyelaras(me)) throw new RalatHttp(403, { error: "forbidden", message: "Anda hanya boleh melihat SKU sendiri." });
      const u = (await pegawaiCawangan(c.env.DB, cawangan)).find((p) => p.id === f.userId);
      if (!u) throw new RalatHttp(404, { error: "not_found", message: "Pegawai tidak dijumpai." });
      user = u;
    }
    const petunjuk = await senaraiPetunjuk(c.env.DB, cawangan);
    const [b, s] = await Promise.all([
      bulanan(c.env.DB, cawangan, tahun, petunjuk, [user.id]),
      sasaran(c.env.DB, petunjuk.map((p) => p.id), tahun),
    ]);
    return c.json({
      tahun,
      pegawai: user,
      petunjuk: petunjuk.map(petunjukKeApi),
      data: baris(petunjuk, b, s, user.id),
      kebenaran: { semua: penyelaras(me) },
    });
  })

  .get("/semua", urus, async (c) => {
    const me = penggunaWajib(c);
    const tahun = tahunDari(c);
    const cawangan = caw(c, me);
    const [petunjuk, pegawai] = await Promise.all([senaraiPetunjuk(c.env.DB, cawangan), pegawaiCawangan(c.env.DB, cawangan)]);
    const [b, s] = await Promise.all([
      bulanan(c.env.DB, cawangan, tahun, petunjuk, pegawai.map((u) => u.id)),
      sasaran(c.env.DB, petunjuk.map((p) => p.id), tahun),
    ]);
    return c.json({
      tahun,
      petunjuk: petunjuk.map(petunjukKeApi),
      pegawai: pegawai.map((u) => ({ ...u, nilai: baris(petunjuk, b, s, u.id) })),
    });
  })

  .get("/eksport", urus, (c) => eksportSku(c))

  .get("/petunjuk", urus, async (c) => {
    const me = penggunaWajib(c);
    return c.json({
      data: (await senaraiPetunjuk(c.env.DB, caw(c, me), false)).map(petunjukKeApi),
      formula: FORMULA_SKU.map((f) => ({ value: f, label: LABEL_FORMULA[f], event: untukEvent(f) })),
    });
  })

  .post("/petunjuk", urus, async (c) => {
    const me = penggunaWajib(c);
    const cawangan = caw(c, me);
    const d = await sahPetunjuk(c, cawangan, null);
    const db = c.env.DB;
    const kini = sekarang();
    const [ins] = await db.batch<{ id: number }>([
      db.prepare(`INSERT INTO sku_petunjuk (cawangan_id, kod, nama, formula, jenis_event_id, jenis_bahan, susunan, aktif, created_at, updated_at)
        VALUES (?1, ?2, ?3, ?4, ?5, ?6, COALESCE(?7, (SELECT COALESCE(MAX(susunan), 0) + 1 FROM sku_petunjuk WHERE cawangan_id = ?1)), ?8, ?9, ?9)
        RETURNING id`).bind(cawangan, d.kod, d.nama, d.formula, d.jenisEventId, d.jenisBahan, d.susunan ?? null, d.aktif ? 1 : 0, kini),
      auditSku(db, me.id, "sku.petunjuk_cipta", `json_object('kod', ?, 'nama', ?)`, d.kod, d.nama, cawangan),
    ]);
    return c.json({ data: petunjukKeApi(await satu(db, ins!.results[0]!.id)) }, 201);
  })

  .put("/petunjuk/:id{[0-9]+}", urus, async (c) => {
    const me = penggunaWajib(c);
    const cawangan = caw(c, me);
    const id = Number(c.req.param("id"));
    const p = await c.env.DB.prepare("SELECT id, susunan FROM sku_petunjuk WHERE id = ? AND cawangan_id = ?").bind(id, cawangan)
      .first<{ id: number; susunan: number }>();
    if (!p) throw new RalatHttp(404, { error: "not_found", message: "Petunjuk tidak dijumpai." });
    const d = await sahPetunjuk(c, cawangan, id);
    const db = c.env.DB;
    await db.batch([
      db.prepare(`UPDATE sku_petunjuk SET kod = ?, nama = ?, formula = ?, jenis_event_id = ?, jenis_bahan = ?, susunan = ?, aktif = ?, updated_at = ?
        WHERE id = ?`).bind(d.kod, d.nama, d.formula, d.jenisEventId, d.jenisBahan, d.susunan ?? p.susunan, d.aktif ? 1 : 0, sekarang(), id),
      auditStmt(db, me.id, "sku.petunjuk_kemaskini", "sku_petunjuk", id, { kod: d.kod, aktif: d.aktif }),
    ]);
    return c.json({ data: petunjukKeApi(await satu(db, id)) });
  })

  /** Grid sasaran: lalai + khusus setiap pegawai bagi tahun dipilih. */
  .get("/sasaran", urus, async (c) => c.json(await grid(c, penggunaWajib(c), tahunDari(c))))

  /** Simpan sasaran secara pukal. sasaran = null memadam nilai (pegawai kembali ke lalai). */
  .put("/sasaran", urus, async (c) => {
    const me = penggunaWajib(c);
    const cawangan = caw(c, me);
    const body = await badanJson(c);
    const r = z.object({
      tahun: tahunL,
      nilai: z.array(z.object({
        petunjukId: intL("Petunjuk tidak sah."),
        userId: z.string({ error: "Pegawai tidak sah." }).nullish(),
        sasaran: intL("Sasaran mesti nombor bulat.").pipe(z.number().min(0, { error: "Sasaran tidak boleh negatif." })
          .max(1_000_000, { error: "Sasaran terlalu besar." })).nullish(),
      }), { error: "Senarai sasaran diperlukan." }).max(2000, { error: "Terlalu banyak nilai." }),
    }).safeParse(body);
    const errors = r.success ? {} : ralatZod(r.error);
    const [pet, peg] = await c.env.DB.batch<{ id: string | number }>([
      c.env.DB.prepare("SELECT id FROM sku_petunjuk WHERE cawangan_id = ?").bind(cawangan),
      c.env.DB.prepare("SELECT id FROM users WHERE status = 'aktif' AND cawangan_id = ?").bind(cawangan),
    ]);
    const petunjukSah = new Set(pet!.results.map((x) => Number(x.id)));
    const pegawaiSah = new Set(peg!.results.map((x) => String(x.id)));
    const senarai = Array.isArray(body.nilai) ? (body.nilai as Record<string, unknown>[]) : [];
    senarai.forEach((n, i) => {
      if (n && typeof n === "object") {
        if (n.petunjukId != null && !petunjukSah.has(Number(n.petunjukId)) && !errors[`nilai.${i}.petunjukId`]) {
          errors[`nilai.${i}.petunjukId`] = ["Petunjuk tidak sah."];
        }
        if (typeof n.userId === "string" && !pegawaiSah.has(n.userId)) errors[`nilai.${i}.userId`] = ["Pegawai tidak sah."];
      }
    });
    if (!r.success || Object.keys(errors).length) throw ralatSah(errors);
    const { tahun, nilai } = r.data;
    // Satu nilai per kunci (terakhir menang), kemudian ganti set-based dalam satu transaksi.
    const ikutKunci = new Map(nilai.map((n) => [`${n.petunjukId}|${n.userId ?? ""}`, n]));
    const json = JSON.stringify([...ikutKunci.values()].map((n) => ({ p: n.petunjukId, u: n.userId ?? null, s: n.sasaran ?? null })));
    const db = c.env.DB;
    const kini = sekarang();
    await db.batch([
      db.prepare(`DELETE FROM sku_sasaran WHERE tahun = ? AND EXISTS (SELECT 1 FROM json_each(?) j
        WHERE j.value->>'p' = sku_sasaran.petunjuk_id AND COALESCE(j.value->>'u', '') = COALESCE(sku_sasaran.user_id, ''))`).bind(tahun, json),
      db.prepare(`INSERT INTO sku_sasaran (petunjuk_id, user_id, tahun, sasaran, created_at, updated_at)
        SELECT j.value->>'p', j.value->>'u', ?, j.value->>'s', ?, ? FROM json_each(?) j WHERE j.value->>'s' IS NOT NULL`)
        .bind(tahun, kini, kini, json),
      auditStmt(db, me.id, "sku.sasaran", "sku_sasaran", String(tahun), { bilangan: nilai.length }),
    ]);
    return c.json(await grid(c, me, tahun));
  });

/** Audit dengan id petunjuk baharu (last_insert_rowid) dalam batch yang sama. */
function auditSku(db: D1Database, userId: string, tindakan: string, dataSql: string, kod: string, nama: string, cawangan: string) {
  return db.prepare(`INSERT INTO audit_logs (user_id, tindakan, entiti, entiti_id, data, ip, created_at)
    SELECT ?, ?, 'sku_petunjuk', CAST(id AS TEXT), ${dataSql}, NULL, ? FROM sku_petunjuk WHERE cawangan_id = ? AND kod = ?`)
    .bind(userId, tindakan, kod, nama, sekarang(), cawangan, kod);
}
