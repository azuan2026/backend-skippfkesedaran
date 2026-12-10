import { Hono } from "hono";
import { z } from "zod";
import { sekarang } from "../lib/asas";
import { audit } from "../lib/audit";
import { RalatHttp, badanJson, sahkan, tidakJumpa } from "../lib/http";
import { ada, type AppEnv } from "../lib/jenis";
import { peranan, penggunaWajib, wajibLogin } from "../lib/sesi";

/** Jenis (dalam URL) → nama jadual. */
export const JENIS_RUJUKAN: Record<string, string> = {
  "jenis-event": "jenis_event",
  daerah: "daerah",
  lokasi: "lokasi",
  "kategori-bahan": "kategori_bahan",
  "kategori-inventori": "kategori_inventori",
};

type Baris = { id: number; nama: string; aktif: number; daerah_id?: number | null; alamat?: string | null };
const keApi = (jadual: string, b: Baris) => ({
  id: b.id, nama: b.nama, aktif: !!b.aktif,
  ...(jadual === "lokasi" ? { daerahId: b.daerah_id ?? null, alamat: b.alamat ?? null } : {}),
});

const boolLaravel = z.union([z.boolean(), z.literal(0), z.literal(1), z.literal("0"), z.literal("1")], {
  error: "Nilai aktif tidak sah.",
}).transform((v) => v === true || v === 1 || v === "1");

const jadualDari = (jenis: string) => {
  const j = JENIS_RUJUKAN[jenis];
  if (!j) throw tidakJumpa();
  return j;
};

async function pendua(db: D1Database, jadual: string, nama: string, kecualiId?: number) {
  const r = await db.prepare(`SELECT 1 FROM ${jadual} WHERE lower(nama) = lower(?) ${kecualiId ? "AND id != ?" : ""} LIMIT 1`)
    .bind(...(kecualiId ? [nama, kecualiId] : [nama])).first();
  return !!r;
}

function skema(jadual: string, separa: boolean) {
  const nama = z.string({ error: "Nama diperlukan." }).min(1, { error: "Nama diperlukan." }).max(200, { error: "Nama terlalu panjang." });
  return z.object({
    nama: separa ? nama.optional() : nama,
    aktif: boolLaravel.optional(),
    ...(jadual === "lokasi"
      ? {
          daerahId: z.coerce.number({ error: "Daerah tidak sah." }).int().nullable().optional(),
          alamat: z.string().max(500).nullable().optional(),
        }
      : {}),
  });
}

async function semakDaerah(db: D1Database, daerahId: unknown) {
  if (daerahId === null || daerahId === undefined) return;
  const r = await db.prepare("SELECT 1 FROM daerah WHERE id = ?").bind(daerahId).first();
  if (!r) throw new RalatHttp(422, { message: "Daerah tidak sah.", errors: { daerahId: ["Daerah tidak sah."] } });
}

function kolum(data: Record<string, unknown>) {
  const out: Record<string, unknown> = {};
  for (const [k, v] of Object.entries(data)) {
    if (v === undefined) continue;
    if (k === "daerahId") out.daerah_id = v;
    else if (k === "aktif") out.aktif = v ? 1 : 0;
    else out[k] = v;
  }
  return out;
}

export const laluanRujukan = new Hono<AppEnv>()
  .use(wajibLogin())
  .get("/", (c) => c.json({ data: Object.keys(JENIS_RUJUKAN) }))
  /** Senarai aktif. `?semua=1` (superadmin sahaja) termasuk yang tidak aktif. */
  .get("/:jenis", async (c) => {
    const jadual = jadualDari(c.req.param("jenis"));
    const semua = c.req.query("semua") === "1" && ada(c.get("pengguna"), "superadmin");
    const r = await c.env.DB.prepare(`SELECT * FROM ${jadual} ${semua ? "" : "WHERE aktif = 1"} ORDER BY nama COLLATE NOCASE`).all<Baris>();
    return c.json({ data: r.results.map((b) => keApi(jadual, b)) });
  })
  .post("/:jenis", peranan("superadmin"), async (c) => {
    const jenis = c.req.param("jenis");
    const jadual = jadualDari(jenis);
    const data = sahkan(skema(jadual, false), await badanJson(c)) as Record<string, unknown> & { nama: string };
    await semakDaerah(c.env.DB, data.daerahId);
    if (await pendua(c.env.DB, jadual, data.nama)) throw new RalatHttp(409, { error: "duplicate", message: "Nama sudah wujud." });
    const k = kolum(data);
    const kini = sekarang();
    const lajur = [...Object.keys(k), "created_at", "updated_at"];
    const b = await c.env.DB.prepare(
      `INSERT INTO ${jadual} (${lajur.join(", ")}) VALUES (${lajur.map(() => "?").join(", ")}) RETURNING *`,
    ).bind(...Object.values(k), kini, kini).first<Baris>();
    await audit(c.env.DB, penggunaWajib(c).id, "rujukan.cipta", jenis, b!.id, data);
    return c.json({ data: keApi(jadual, b!) }, 201);
  })
  .patch("/:jenis/:id", peranan("superadmin"), async (c) => {
    const jenis = c.req.param("jenis");
    const jadual = jadualDari(jenis);
    if (!/^\d+$/.test(c.req.param("id"))) throw tidakJumpa();
    const id = Number(c.req.param("id"));
    const wujud = await c.env.DB.prepare(`SELECT id FROM ${jadual} WHERE id = ?`).bind(id).first();
    if (!wujud) throw new RalatHttp(404, { error: "not_found" });
    const data = sahkan(skema(jadual, true), await badanJson(c)) as Record<string, unknown> & { nama?: string };
    await semakDaerah(c.env.DB, data.daerahId);
    if (data.nama && (await pendua(c.env.DB, jadual, data.nama, id))) {
      throw new RalatHttp(409, { error: "duplicate", message: "Nama sudah wujud." });
    }
    const k = kolum(data);
    const set = Object.keys(k).map((x) => `${x} = ?`);
    const b = await c.env.DB.prepare(
      `UPDATE ${jadual} SET ${[...set, "updated_at = ?"].join(", ")} WHERE id = ? RETURNING *`,
    ).bind(...Object.values(k), sekarang(), id).first<Baris>();
    await audit(c.env.DB, penggunaWajib(c).id, "rujukan.kemaskini", jenis, id, data);
    return c.json({ data: keApi(jadual, b!) });
  });
