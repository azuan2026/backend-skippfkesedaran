import { Hono } from "hono";
import { z } from "zod";
import { sekarang, ulid } from "../lib/asas";
import { auditStmt } from "../lib/audit";
import { cawanganDari, penyelaras } from "../lib/event";
import { RalatHttp, badanJson, kueri, ralatSah, sahkan } from "../lib/http";
import { batchDijaga, penjaga, suka } from "../lib/inventori";
import type { AppEnv, Ctx, Pengguna } from "../lib/jenis";
import { iso } from "../lib/masa";
import { ralatZod } from "../lib/sah";
import { penggunaWajib, peranan, wajibLogin } from "../lib/sesi";
import { hidangFail, semakKuota } from "../lib/storan";

/** Repositori templat dokumen (setara TemplatController + config/templat.php). */

const HAD_MB = 25;
export const KATEGORI_TEMPLAT = ["kertas_kerja", "surat", "borang", "lain"] as const;

const JENIS_FAIL: Record<string, string> = {
  docx: "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
  doc: "application/msword",
  xlsx: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
  xls: "application/vnd.ms-excel",
  pptx: "application/vnd.openxmlformats-officedocument.presentationml.presentation",
  ppt: "application/vnd.ms-powerpoint",
  pdf: "application/pdf",
  odt: "application/vnd.oasis.opendocument.text",
  ods: "application/vnd.oasis.opendocument.spreadsheet",
  rtf: "application/rtf",
  txt: "text/plain",
};
type Keluarga = "zip" | "ole" | "pdf" | "teks";
const KELUARGA: Record<string, Keluarga> = {
  docx: "zip", xlsx: "zip", pptx: "zip", odt: "zip", ods: "zip", doc: "ole", xls: "ole", ppt: "ole", pdf: "pdf", rtf: "teks", txt: "teks",
};

/** Keluarga kandungan sebenar dari bait pertama (setara finfo + config keluarga). */
export function keluargaFail(b: Uint8Array): Keluarga | null {
  const h = (s: number[]) => s.every((v, i) => b[i] === v);
  if (h([0x50, 0x4b, 0x03, 0x04])) return "zip";
  if (h([0xd0, 0xcf, 0x11, 0xe0, 0xa1, 0xb1, 0x1a, 0xe1])) return "ole";
  if (h([0x25, 0x50, 0x44, 0x46, 0x2d])) return "pdf";
  if (b.length && !b.includes(0) && !h([0x4d, 0x5a])) return "teks";
  return null;
}

const tidakJumpa = () => new RalatHttp(404, { error: "not_found", message: "Templat tidak dijumpai." });
const urus = peranan("penyelaras", "superadmin");
const caw = (c: Ctx, me: Pengguna) => cawanganDari(me, c.env);
const sambungan = (nama: string) => (nama.includes(".") ? nama.split(".").pop()!.toLowerCase() : "");
const ralatFail = (m: string) => ralatSah({ fail: [m] });
const FORMAT_SAH = `Format fail tidak disokong. Dibenarkan: ${Object.keys(JENIS_FAIL).join(", ").toUpperCase()}.`;

type BarisTemplat = {
  id: string; cawangan_id: string; tajuk: string; kategori: string; keterangan: string | null; versi: number;
  muat_turun: number; dicipta_oleh: string; created_at: string; updated_at: string;
};
type BarisVersi = {
  id: number; templat_id: string; versi: number; storage_key: string; nama_fail: string; mime: string; saiz: number;
  catatan: string | null; user_id: string; created_at: string; u_name: string | null;
};

const PILIH_VERSI = "SELECT v.*, u.name AS u_name FROM templat_versi v LEFT JOIN users u ON u.id = v.user_id";

const versiKeApi = (v: BarisVersi) => ({
  versi: v.versi,
  namaFail: v.nama_fail,
  format: sambungan(v.nama_fail),
  saiz: v.saiz,
  catatan: v.catatan,
  oleh: { id: v.user_id, name: v.u_name },
  masa: iso(v.created_at),
});

function templatKeApi(t: BarisTemplat, semasa: BarisVersi | undefined) {
  return {
    id: t.id,
    tajuk: t.tajuk,
    kategori: t.kategori,
    keterangan: t.keterangan,
    versi: t.versi,
    muatTurun: t.muat_turun,
    fail: semasa ? versiKeApi(semasa) : null,
    dikemaskini: iso(t.updated_at),
  };
}

async function cari(c: Ctx, id: string, me: Pengguna) {
  const t = await c.env.DB.prepare("SELECT * FROM templat WHERE id = ? AND cawangan_id = ? AND deleted_at IS NULL")
    .bind(id, caw(c, me)).first<BarisTemplat>();
  if (!t) throw tidakJumpa();
  return t;
}

async function butiran(c: Ctx, id: string, me: Pengguna) {
  const [t, v] = await c.env.DB.batch<unknown>([
    c.env.DB.prepare("SELECT * FROM templat WHERE id = ? AND cawangan_id = ? AND deleted_at IS NULL").bind(id, caw(c, me)),
    c.env.DB.prepare(`${PILIH_VERSI} WHERE v.templat_id = ? ORDER BY v.versi DESC`).bind(id),
  ]);
  const baris = t!.results[0] as BarisTemplat | undefined;
  if (!baris) throw tidakJumpa();
  const versi = v!.results as BarisVersi[];
  return {
    ...templatKeApi(baris, versi[0]),
    sejarahVersi: versi.map(versiKeApi),
    kebenaran: { urus: penyelaras(me) },
  };
}

// ── Pengesahan ────────────────────────────────────────────────────────────────

const skemaMeta = z.object({
  tajuk: z.string({ error: "Isi tajuk templat." }).trim().min(1, { error: "Isi tajuk templat." }).max(200, { error: "Tajuk terlalu panjang." }),
  kategori: z.enum(KATEGORI_TEMPLAT, { error: "Pilih kategori." }),
  keterangan: z.string().max(2000, { error: "Keterangan terlalu panjang." }).nullish(),
});
const skemaCatatan = z.string().max(500, { error: "Catatan terlalu panjang." }).nullish();

/** Fail dihantar sebagai badan mentah (metadata dalam query) supaya distrim terus ke R2 tanpa parsing multipart. */
function semakFail(c: Ctx, errors: Record<string, string[]>) {
  const saiz = Number(c.req.header("content-length") ?? "0");
  const nama = (c.req.query("namaFail") ?? "").trim().slice(0, 250);
  if (!saiz || !c.req.raw.body || !nama) (errors.fail ??= []).push("Pilih fail templat.");
  else if (saiz > HAD_MB * 1024 * 1024) (errors.fail ??= []).push(`Fail melebihi ${HAD_MB} MB.`);
  else if (!JENIS_FAIL[sambungan(nama)]) (errors.fail ??= []).push(FORMAT_SAH);
  return { saiz, nama };
}

/** Strim badan ke R2, kemudian sahkan kandungan sebenar (bait pertama) — buang jika menyamar. */
async function simpanFail(c: Ctx, templatId: string, n: number, nama: string, saiz: number) {
  const ext = sambungan(nama);
  const kuota = await semakKuota(c.env, saiz);
  if (kuota) throw ralatFail(kuota);
  const key = `templat/${templatId}/v${n}-${ulid().toLowerCase()}.${ext}`;
  const { readable, writable } = new FixedLengthStream(saiz);
  const paip = c.req.raw.body!.pipeTo(writable).catch(() => undefined);
  try {
    await c.env.BAHAN.put(key, readable, { httpMetadata: { contentType: JENIS_FAIL[ext]! } });
  } catch {
    throw ralatFail("Fail tidak diterima sepenuhnya. Cuba lagi.");
  } finally {
    await paip;
  }
  const awal = await c.env.BAHAN.get(key, { range: { offset: 0, length: 512 } });
  const bait = awal ? new Uint8Array(await awal.arrayBuffer()) : new Uint8Array();
  if (keluargaFail(bait) !== KELUARGA[ext]) {
    await c.env.BAHAN.delete(key);
    throw ralatFail(FORMAT_SAH);
  }
  return { key, mime: JENIS_FAIL[ext]! };
}

const versiStmt = (db: D1Database, t: string, n: number, f: { key: string; mime: string }, nama: string, saiz: number,
  catatan: string | null | undefined, userId: string, kini: string) =>
  db.prepare(`INSERT INTO templat_versi (templat_id, versi, storage_key, nama_fail, mime, saiz, catatan, user_id, created_at)
    VALUES (?,?,?,?,?,?,?,?,?)`).bind(t, n, f.key, nama, f.mime, saiz, catatan ?? null, userId, kini);

export const laluanTemplat = new Hono<AppEnv>()
  .use(wajibLogin())

  .get("/", async (c) => {
    const me = penggunaWajib(c);
    const f = sahkan(z.object({
      q: z.string().max(100).nullish(),
      kategori: z.enum(KATEGORI_TEMPLAT, { error: "Kategori tidak sah." }).nullish(),
    }), kueri(c));
    const syarat = ["t.cawangan_id = ?", "t.deleted_at IS NULL"];
    const nilai: unknown[] = [caw(c, me)];
    if (f.kategori) { syarat.push("t.kategori = ?"); nilai.push(f.kategori); }
    if (f.q) {
      syarat.push("(t.tajuk LIKE ? ESCAPE '\\' OR t.keterangan LIKE ? ESCAPE '\\')");
      nilai.push(suka(f.q), suka(f.q));
    }
    const rows = (await c.env.DB.prepare(
      `SELECT t.*, (SELECT json_object('id', v.id, 'templat_id', v.templat_id, 'versi', v.versi, 'nama_fail', v.nama_fail,
          'saiz', v.saiz, 'catatan', v.catatan, 'user_id', v.user_id, 'created_at', v.created_at, 'u_name', u.name)
        FROM templat_versi v LEFT JOIN users u ON u.id = v.user_id WHERE v.templat_id = t.id ORDER BY v.versi DESC LIMIT 1) AS semasa_json
       FROM templat t WHERE ${syarat.join(" AND ")} ORDER BY t.kategori, t.tajuk COLLATE NOCASE`,
    ).bind(...nilai).all<BarisTemplat & { semasa_json: string | null }>()).results;
    return c.json({
      data: rows.map((t) => templatKeApi(t, t.semasa_json ? JSON.parse(t.semasa_json) : undefined)),
      kebenaran: { urus: penyelaras(me) },
    });
  })

  .get("/:id", async (c) => c.json({ data: await butiran(c, c.req.param("id"), penggunaWajib(c)) }))

  /** Pautan muat turun (versi terkini atau ?versi=n); kaunter muat turun bertambah. */
  .get("/:id/muat-turun", async (c) => {
    const me = penggunaWajib(c);
    const t = await cari(c, c.req.param("id"), me);
    const n = Number(c.req.query("versi") ?? t.versi);
    const v = await c.env.DB.prepare("SELECT nama_fail FROM templat_versi WHERE templat_id = ? AND versi = ?")
      .bind(t.id, Number.isInteger(n) ? n : -1).first<{ nama_fail: string }>();
    if (!v) throw new RalatHttp(404, { error: "not_found", message: "Versi tidak dijumpai." });
    await c.env.DB.prepare("UPDATE templat SET muat_turun = muat_turun + 1 WHERE id = ?").bind(t.id).run();
    return c.json({ data: { url: `/api/templat/${t.id}/fail?versi=${n}`, namaFail: namaMuatTurun(t.tajuk, n, v.nama_fail) } });
  })

  /** Strim fail versi dari R2 (attachment). */
  .get("/:id/fail", async (c) => {
    const me = penggunaWajib(c);
    const t = await cari(c, c.req.param("id"), me);
    const n = Number(c.req.query("versi") ?? t.versi);
    const v = await c.env.DB.prepare("SELECT storage_key, nama_fail, mime FROM templat_versi WHERE templat_id = ? AND versi = ?")
      .bind(t.id, Number.isInteger(n) ? n : -1).first<{ storage_key: string; nama_fail: string; mime: string }>();
    if (!v) throw new RalatHttp(404, { error: "not_found", message: "Versi tidak dijumpai." });
    return hidangFail(c.req.raw, c.env.BAHAN, v.storage_key, { mime: v.mime, nama: namaMuatTurun(t.tajuk, n, v.nama_fail), muatTurun: true });
  })

  .post("/", urus, async (c) => {
    const me = penggunaWajib(c);
    const q = kueri(c);
    const r = skemaMeta.extend({ catatan: skemaCatatan }).safeParse(q);
    const errors = r.success ? {} : ralatZod(r.error);
    const { saiz, nama } = semakFail(c, errors);
    if (!r.success || Object.keys(errors).length) throw ralatSah(errors);
    const d = r.data;
    const id = ulid().toLowerCase();
    const f = await simpanFail(c, id, 1, nama, saiz);
    const db = c.env.DB;
    const kini = sekarang();
    await db.batch([
      db.prepare(`INSERT INTO templat (id, cawangan_id, tajuk, kategori, keterangan, versi, muat_turun, dicipta_oleh, created_at, updated_at)
        VALUES (?,?,?,?,?,1,0,?,?,?)`).bind(id, caw(c, me), d.tajuk, d.kategori, d.keterangan ?? null, me.id, kini, kini),
      versiStmt(db, id, 1, f, nama, saiz, d.catatan, me.id, kini),
      auditStmt(db, me.id, "templat.cipta", "templat", id, { tajuk: d.tajuk }),
    ]);
    return c.json({ data: await butiran(c, id, me) }, 201);
  })

  .put("/:id", urus, async (c) => {
    const me = penggunaWajib(c);
    const t = await cari(c, c.req.param("id"), me);
    const d = sahkan(skemaMeta, await badanJson(c));
    const db = c.env.DB;
    await db.batch([
      db.prepare("UPDATE templat SET tajuk = ?, kategori = ?, keterangan = ?, updated_at = ? WHERE id = ?")
        .bind(d.tajuk, d.kategori, d.keterangan ?? null, sekarang(), t.id),
      auditStmt(db, me.id, "templat.kemaskini", "templat", t.id, { tajuk: d.tajuk }),
    ]);
    return c.json({ data: await butiran(c, t.id, me) });
  })

  /** Muat naik versi baharu. Pengawal: versi tidak berubah sejak dibaca (dua muat naik serentak → 409). */
  .post("/:id/versi", urus, async (c) => {
    const me = penggunaWajib(c);
    const t = await cari(c, c.req.param("id"), me);
    const r = z.object({ catatan: skemaCatatan }).safeParse(kueri(c));
    const errors = r.success ? {} : ralatZod(r.error);
    const { saiz, nama } = semakFail(c, errors);
    if (!r.success || Object.keys(errors).length) throw ralatSah(errors);
    const n = t.versi + 1;
    const f = await simpanFail(c, t.id, n, nama, saiz);
    const db = c.env.DB;
    const kini = sekarang();
    try {
      await batchDijaga(db, [
        penjaga(db, "(SELECT versi FROM templat WHERE id = ?) = ?", t.id, t.versi),
        versiStmt(db, t.id, n, f, nama, saiz, r.data.catatan, me.id, kini),
        db.prepare("UPDATE templat SET versi = ?, updated_at = ? WHERE id = ?").bind(n, kini, t.id),
        auditStmt(db, me.id, "templat.versi", "templat", t.id, { tajuk: t.tajuk, versi: n }),
      ]);
    } catch (e) {
      await c.env.BAHAN.delete(f.key);
      throw e;
    }
    return c.json({ data: await butiran(c, t.id, me) });
  })

  /** Padam lembut: fail dikekalkan untuk audit. */
  .delete("/:id", urus, async (c) => {
    const me = penggunaWajib(c);
    const t = await cari(c, c.req.param("id"), me);
    const db = c.env.DB;
    await db.batch([
      db.prepare("UPDATE templat SET deleted_at = ? WHERE id = ?").bind(sekarang(), t.id),
      auditStmt(db, me.id, "templat.padam", "templat", t.id, { tajuk: t.tajuk }),
    ]);
    return c.json({ ok: true });
  });

/** "Tajuk v2.docx" (aksara terlarang dibuang; versi 1 tanpa akhiran). */
function namaMuatTurun(tajuk: string, n: number, namaFail: string) {
  const asas = (tajuk.replace(/[\\/:*?"<>|]+/g, "") || "templat").slice(0, 120);
  return `${asas}${n > 1 ? ` v${n}` : ""}.${sambungan(namaFail)}`;
}
