import { Hono } from "hono";
import { z } from "zod";
import { sekarang, ulid } from "../lib/asas";
import { auditStmt } from "../lib/audit";
import {
  PILIH_BAHAN, bahanButiranKeApi, bahanKeApi, bolehPadamBahan, bolehSemakBahan, bolehSuntingBahan, bolehLihatBahan,
  muatBahan, namaMuatTurun, penyelarasBahan, rekodAkses, syaratLihatBahan, type BarisBahan, type ButiranBahan,
} from "../lib/bahan";
import { cawanganDari, syaratLihat } from "../lib/event";
import { RalatHttp, badanJson, kueri, ralatSah, sahkan } from "../lib/http";
import type { AppEnv, Ctx, Pengguna } from "../lib/jenis";
import { kepada, keputusanSemakan, type Penerima } from "../lib/notifikasi";
import { intL, ralatZod } from "../lib/sah";
import { penggunaWajib, peranan, wajibLogin } from "../lib/sesi";
import {
  JENIS_BAHAN, MIME, bilBahagian, hadSaiz, hidangFail, mimeSepadan, multipart, ringkasanStoran, saizBahagian,
  saizBahagianKe, semakKuota, sniff, type JenisBahan,
} from "../lib/storan";

const HAL = 24;
const HAD_THUMB = 2 * 1024 * 1024;

const tidakJumpa = () => new RalatHttp(404, { error: "not_found", message: "Bahan tidak dijumpai." });
const dilarang = (message: string) => new RalatHttp(403, { error: "forbidden", message });
const tidakSah = (medan: string, mesej: string) => ralatSah({ [medan]: [mesej] });
const frontend = (c: Ctx) => String(c.env.FRONTEND_URL).replace(/\/$/, "");

/** Bahan yang boleh dilihat pengguna (404 jika tidak). */
async function cari(c: Ctx, id: string, me: Pengguna): Promise<ButiranBahan> {
  const d = await muatBahan(c.env.DB, id, cawanganDari(me, c.env));
  if (!d || !bolehLihatBahan(d.b, me)) throw tidakJumpa();
  return d;
}

async function butiran(c: Ctx, id: string, me: Pengguna) {
  return bahanButiranKeApi((await muatBahan(c.env.DB, id, cawanganDari(me, c.env)))!, me);
}

type Draf = { id: string; storage_key: string; upload_id: string | null; saiz: number; mime: string; jenis: string; tajuk: string; thumbnail_key: string | null };

async function drafSendiri(c: Ctx, id: string, me: Pengguna): Promise<Draf> {
  const d = await c.env.DB.prepare(
    `SELECT id, storage_key, upload_id, saiz, mime, jenis, tajuk, thumbnail_key FROM bahan
     WHERE id = ? AND cawangan_id = ? AND dimuat_naik_oleh = ? AND status = 'draf' AND deleted_at IS NULL`,
  ).bind(id, cawanganDari(me, c.env), me.id).first<Draf>();
  if (!d) throw tidakJumpa();
  return d;
}

const pelanUpload = (c: Ctx, d: { upload_id: string | null; saiz: number }) => ({
  mod: d.upload_id ? "multipart" : "tunggal",
  saizBahagian: saizBahagian(c.env),
  bilBahagian: d.upload_id ? bilBahagian(c.env, d.saiz) : 1,
});

/** Buang draf sepenuhnya (rekod + fail + upload separuh jalan). */
async function buangDraf(env: Env, d: Draf) {
  if (d.upload_id) await env.BAHAN.resumeMultipartUpload(d.storage_key, d.upload_id).abort().catch(() => undefined);
  await env.BAHAN.delete([d.storage_key, ...(d.thumbnail_key ? [d.thumbnail_key] : [])]);
  await env.DB.prepare("DELETE FROM bahan WHERE id = ?").bind(d.id).run();
}

/** Pautan event: mesti boleh dilihat dan diluluskan/selesai. */
async function semakEvent(c: Ctx, eventId: string | null | undefined, me: Pengguna): Promise<string | null> {
  if (!eventId) return null;
  const [lihat, nilai] = syaratLihat(me);
  const e = await c.env.DB.prepare(`SELECT e.status FROM events e WHERE e.id = ? AND e.cawangan_id = ? AND ${lihat}`)
    .bind(eventId, cawanganDari(me, c.env), ...nilai).first<{ status: string }>();
  if (!e) return "Event tidak dijumpai.";
  if (!["diluluskan", "selesai"].includes(e.status)) return "Bahan hanya boleh dipautkan kepada event yang diluluskan atau selesai.";
  return null;
}

const METADATA = {
  tajuk: z.string({ error: "Isi tajuk bahan." }).max(200, { error: "Tajuk terlalu panjang (maks 200 aksara)." }),
  keterangan: z.string().max(5000).nullish(),
  eventId: z.string().max(26).nullish(),
  tarikh: z.string({ error: "Isi tarikh." }).regex(/^\d{4}-\d{2}-\d{2}$/, { error: "Tarikh tidak sah." })
    .refine((s) => !Number.isNaN(Date.parse(`${s}T00:00:00Z`)), { error: "Tarikh tidak sah." }),
  daerahId: intL("Pilih daerah."),
  lokasiId: intL("Lokasi tidak sah.").nullish(),
  tempat: z.string().max(300).nullish(),
  kebenaranGambar: z.boolean({ error: "Nilai tidak sah." }).nullish(),
  pegawaiIds: z.array(z.string(), { error: "Senarai pegawai tidak sah." }).max(50).nullish(),
  kategoriIds: z.array(intL("Topik tidak sah."), { error: "Pilih sekurang-kurangnya satu topik." })
    .min(1, { error: "Pilih sekurang-kurangnya satu topik." }).max(10),
};
const BORANG_BARU = z.object({
  ...METADATA,
  jenis: z.enum(JENIS_BAHAN, { error: "Pilih jenis bahan." }),
  fail: z.object(
    {
      nama: z.string({ error: "Nama fail diperlukan." }).max(255),
      saiz: intL("Saiz fail tidak sah.").pipe(z.number().min(1, { error: "Fail kosong." })),
      mime: z.string({ error: "Jenis fail diperlukan." }).max(100),
    },
    { error: "Pilih fail untuk dimuat naik." },
  ),
});
const BORANG_SUNTING = z.object(METADATA);
type Borang = z.infer<typeof BORANG_SUNTING> & Partial<z.infer<typeof BORANG_BARU>>;

async function sahBorang(c: Ctx, baru: boolean): Promise<Borang> {
  const data = await badanJson(c);
  const err: Record<string, string[]> = {};
  if (!baru) for (const k of ["jenis", "fail"]) if (k in data && data[k] !== null) err[k] = ["Medan ini tidak boleh diubah."];
  const r = (baru ? BORANG_BARU : BORANG_SUNTING).safeParse(data);
  if (!r.success) ralatZod(r.error, err);
  const d = (r.success ? r.data : {}) as Partial<Borang>;
  const db = c.env.DB;
  const ada = async (sql: string, ...v: unknown[]) => Boolean(await db.prepare(sql).bind(...v).first());

  if (d.daerahId !== undefined && !err.daerahId && !(await ada("SELECT 1 FROM daerah WHERE id = ?", d.daerahId))) {
    err.daerahId = ["Daerah tidak sah."];
  }
  if (d.lokasiId && !(await ada("SELECT 1 FROM lokasi WHERE id = ?", d.lokasiId))) err.lokasiId = ["Lokasi tidak sah."];
  const peg = [...new Set(d.pegawaiIds ?? [])];
  if (peg.length) {
    const aktif = new Set((await db.prepare(`SELECT id FROM users WHERE status = 'aktif' AND id IN (${peg.map(() => "?").join(",")})`)
      .bind(...peg).all<{ id: string }>()).results.map((x) => x.id));
    (d.pegawaiIds ?? []).forEach((id, i) => { if (!aktif.has(id)) err[`pegawaiIds.${i}`] = ["Pegawai terlibat mesti pegawai aktif."]; });
  }
  const kat = [...new Set(d.kategoriIds ?? [])];
  if (kat.length) {
    const aktif = new Set((await db.prepare(`SELECT id FROM kategori_bahan WHERE aktif = 1 AND id IN (${kat.map(() => "?").join(",")})`)
      .bind(...kat).all<{ id: number }>()).results.map((x) => x.id));
    (d.kategoriIds ?? []).forEach((id, i) => { if (!aktif.has(id)) err[`kategoriIds.${i}`] = ["Topik tidak sah."]; });
  }
  if (Object.keys(err).length) throw ralatSah(err);
  return d as Borang;
}

const kolum = (d: Borang) => ({
  tajuk: d.tajuk.trim(),
  keterangan: d.keterangan ?? null,
  event_id: d.eventId ?? null,
  tarikh: d.tarikh,
  daerah_id: d.daerahId,
  lokasi_id: d.lokasiId ?? null,
  tempat: d.lokasiId ? null : (d.tempat ?? null),
  kebenaran_gambar: d.kebenaranGambar === undefined || d.kebenaranGambar === null ? null : Number(d.kebenaranGambar),
});

function stmtRelasi(db: D1Database, id: string, d: Borang) {
  return [
    db.prepare("DELETE FROM bahan_pegawai WHERE bahan_id = ?").bind(id),
    db.prepare("DELETE FROM bahan_kategori WHERE bahan_id = ?").bind(id),
    ...[...new Set(d.pegawaiIds ?? [])].map((u) => db.prepare("INSERT INTO bahan_pegawai (bahan_id, user_id) VALUES (?, ?)").bind(id, u)),
    ...[...new Set(d.kategoriIds)].map((k) => db.prepare("INSERT INTO bahan_kategori (bahan_id, kategori_bahan_id) VALUES (?, ?)").bind(id, k)),
  ];
}

/** Badan permintaan dengan panjang tetap (syarat R2 untuk strim). */
function badanTetap(req: Request, panjang: number) {
  const cl = req.headers.get("content-length");
  if (cl !== null && Number(cl) !== panjang) throw new RalatHttp(400, { error: "saiz_salah", message: "Saiz bahagian tidak sepadan." });
  if (!req.body) throw new RalatHttp(400, { error: "saiz_salah", message: "Tiada kandungan." });
  const { readable, writable } = new FixedLengthStream(panjang);
  const paip = req.body.pipeTo(writable).catch(() => undefined);
  return { readable, paip };
}

async function semak(c: Ctx, ke: "diluluskan" | "ditolak") {
  const me = penggunaWajib(c);
  const d = await cari(c, c.req.param("id")!, me);
  if (!penyelarasBahan(me)) throw dilarang("Hanya Penyelaras Kesedaran boleh menyemak bahan.");
  if (!bolehSemakBahan(d.b, me)) throw new RalatHttp(409, { error: "invalid_state", message: "Bahan ini tidak menunggu kelulusan." });
  const sebab = ke === "ditolak"
    ? sahkan(z.object({ sebab: z.string({ error: "Nyatakan sebab penolakan." }).max(1000) }), await badanJson(c)).sebab
    : null;
  const db = c.env.DB;
  const kini = sekarang();
  await db.batch([
    db.prepare("UPDATE bahan SET status = ?, sebab = ?, disemak_oleh = ?, disemak_pada = ?, updated_at = ? WHERE id = ?")
      .bind(ke, sebab, me.id, kini, kini, d.b.id),
    auditStmt(db, me.id, ke === "diluluskan" ? "bahan.lulus" : "bahan.tolak", "bahan", d.b.id, sebab ? { tajuk: d.b.tajuk, sebab } : { tajuk: d.b.tajuk }),
  ]);
  const pemuat = await db.prepare("SELECT id, status FROM users WHERE id = ?").bind(d.b.dimuat_naik_oleh).first<{ id: string; status: string }>();
  await kepada(db, [pemuat as Penerima], keputusanSemakan(frontend(c), "bahan", d.b.tajuk, ke === "diluluskan", sebab, `/bahan/${d.b.id}`, me.name), me.id);
  return c.json({ data: await butiran(c, d.b.id, me) });
}

export const laluanBahan = new Hono<AppEnv>()
  .use(wajibLogin())

  /** Galeri. Tapis: q, jenis, status, eventId, daerahId, pegawaiId, kategoriId, dari/hingga, saya=1, page. */
  .get("/", async (c) => {
    const me = penggunaWajib(c);
    const q = sahkan(z.object({
      q: z.string().max(200).nullish(),
      jenis: z.enum(JENIS_BAHAN, { error: "Jenis tidak sah." }).nullish(),
      status: z.enum(["draf", "menunggu", "diluluskan", "ditolak"], { error: "Status tidak sah." }).nullish(),
      eventId: z.string().max(26).nullish(),
      daerahId: intL().nullish(),
      pegawaiId: z.string().max(26).nullish(),
      kategoriId: intL().nullish(),
      dari: z.string().regex(/^\d{4}-\d{2}-\d{2}/, { error: "Tarikh tidak sah." }).nullish(),
      hingga: z.string().regex(/^\d{4}-\d{2}-\d{2}/, { error: "Tarikh tidak sah." }).nullish(),
      saya: z.literal("1", { error: "Nilai tidak sah." }).nullish(),
      page: intL().pipe(z.number().min(1)).nullish(),
    }), kueri(c));
    const [lihat, nilaiLihat] = syaratLihatBahan(me);
    const s = ["b.cawangan_id = ?", "b.deleted_at IS NULL", lihat];
    const v: unknown[] = [cawanganDari(me, c.env), ...nilaiLihat];
    const tambah = (sql: string, ...x: unknown[]) => { s.push(sql); v.push(...x); };
    if (q.jenis) tambah("b.jenis = ?", q.jenis);
    if (q.status) tambah("b.status = ?", q.status); else tambah("b.status != 'draf'");
    if (q.eventId) tambah("b.event_id = ?", q.eventId);
    if (q.daerahId) tambah("b.daerah_id = ?", q.daerahId);
    if (q.pegawaiId) tambah("(b.dimuat_naik_oleh = ? OR EXISTS (SELECT 1 FROM bahan_pegawai bp WHERE bp.bahan_id = b.id AND bp.user_id = ?))", q.pegawaiId, q.pegawaiId);
    if (q.kategoriId) tambah("EXISTS (SELECT 1 FROM bahan_kategori bk WHERE bk.bahan_id = b.id AND bk.kategori_bahan_id = ?)", q.kategoriId);
    if (q.dari) tambah("b.tarikh >= ?", q.dari.slice(0, 10));
    if (q.hingga) tambah("b.tarikh <= ?", q.hingga.slice(0, 10));
    if (q.saya === "1") tambah("b.dimuat_naik_oleh = ?", me.id);
    const cari = q.q?.trim();
    if (cari) {
      const k = `%${cari.replace(/[\\%_]/g, (m) => `\\${m}`)}%`;
      const suka = (kol: string) => `${kol} LIKE ? ESCAPE '\\'`;
      tambah(`(${suka("b.tajuk")} OR ${suka("b.keterangan")} OR ${suka("b.tempat")}
        OR EXISTS (SELECT 1 FROM events e2 WHERE e2.id = b.event_id AND ${suka("e2.nama")}))`, k, k, k, k);
    }
    const page = q.page ?? 1;
    const where = s.join(" AND ");
    const [jum, data] = await c.env.DB.batch([
      c.env.DB.prepare(`SELECT COUNT(*) AS n FROM bahan b WHERE ${where}`).bind(...v),
      c.env.DB.prepare(`${PILIH_BAHAN} WHERE ${where} ORDER BY b.tarikh DESC, b.created_at DESC LIMIT ${HAL} OFFSET ${(page - 1) * HAL}`).bind(...v),
    ]);
    return c.json({
      data: (data!.results as BarisBahan[]).map(bahanKeApi),
      page, pageSize: HAL, total: (jum!.results[0] as { n: number }).n,
    });
  })

  /** Had saiz & jenis fail dibenarkan (untuk borang upload). */
  .get("/tetapan", (c) =>
    c.json({ data: Object.fromEntries(JENIS_BAHAN.map((j) => [j, { hadSaiz: hadSaiz(c.env, j), mime: MIME[j] }])) }))

  /** Cipta rekod draf + mula upload. Pelayar kemudian PUT bahagian ke /upload/bahagian. */
  .post("/", async (c) => {
    const me = penggunaWajib(c);
    const d = await sahBorang(c, true);
    const jenis = d.jenis as JenisBahan;
    const mime = d.fail!.mime.toLowerCase();
    const saiz = d.fail!.saiz;
    const ext = MIME[jenis][mime];
    if (!ext) throw tidakSah("fail.mime", `Jenis fail ini tidak dibenarkan untuk ${jenis}.`);
    if (saiz > hadSaiz(c.env, jenis)) throw tidakSah("fail.saiz", `Saiz fail melebihi had ${Math.round(hadSaiz(c.env, jenis) / 1048576)} MB.`);
    const penuh = await semakKuota(c.env, saiz);
    if (penuh) throw tidakSah("fail.saiz", penuh);
    const ralatEvent = await semakEvent(c, d.eventId, me);
    if (ralatEvent) throw tidakSah("eventId", ralatEvent);

    const id = ulid();
    const caw = cawanganDari(me, c.env);
    const key = `${caw}/bahan/${id}/asal.${ext}`;
    const uploadId = multipart(c.env, saiz)
      ? (await c.env.BAHAN.createMultipartUpload(key, { httpMetadata: { contentType: mime } })).uploadId
      : null;
    const kini = sekarang();
    const lajur = {
      ...kolum(d), id, cawangan_id: caw, jenis, status: "draf", storage_key: key, nama_fail: [...d.fail!.nama].slice(0, 255).join(""),
      mime, saiz, upload_id: uploadId, dimuat_naik_oleh: me.id, created_at: kini, updated_at: kini,
    };
    const db = c.env.DB;
    await db.batch([
      db.prepare(`INSERT INTO bahan (${Object.keys(lajur).join(",")}) VALUES (${Object.keys(lajur).map(() => "?").join(",")})`)
        .bind(...Object.values(lajur)),
      ...stmtRelasi(db, id, d).slice(2),
    ]);
    return c.json({ data: await butiran(c, id, me), upload: pelanUpload(c, { upload_id: uploadId, saiz }) }, 201);
  })

  .get("/:id", async (c) => {
    const me = penggunaWajib(c);
    const d = await cari(c, c.req.param("id"), me);
    if (d.b.status === "diluluskan") {
      await c.env.DB.batch(rekodAkses(c.env.DB, d.b.id, me.id, "paparan", sekarang()));
      d.b.bil_paparan++;
    }
    return c.json({ data: bahanButiranKeApi(d, me) });
  })

  .put("/:id", async (c) => {
    const me = penggunaWajib(c);
    const d = await cari(c, c.req.param("id"), me);
    if (!bolehSuntingBahan(d.b, me)) throw dilarang("Bahan ini tidak boleh disunting.");
    const f = await sahBorang(c, false);
    if ((f.eventId ?? null) !== d.b.event_id) {
      const e = await semakEvent(c, f.eventId, me);
      if (e) throw tidakSah("eventId", e);
    }
    const hantarSemula = d.b.status === "ditolak";
    const kini = sekarang();
    const k: Record<string, unknown> = { ...kolum(f), updated_at: kini };
    if (hantarSemula) Object.assign(k, { status: "menunggu", sebab: null, disemak_oleh: null, disemak_pada: null, dihantar_pada: kini });
    const db = c.env.DB;
    await db.batch([
      db.prepare(`UPDATE bahan SET ${Object.keys(k).map((x) => `${x} = ?`).join(", ")} WHERE id = ?`).bind(...Object.values(k), d.b.id),
      ...stmtRelasi(db, d.b.id, f),
      auditStmt(db, me.id, "bahan.kemaskini", "bahan", d.b.id, { tajuk: k.tajuk, hantarSemula }),
    ]);
    return c.json({ data: await butiran(c, d.b.id, me) });
  })

  .delete("/:id", async (c) => {
    const me = penggunaWajib(c);
    const d = await cari(c, c.req.param("id"), me);
    if (!bolehPadamBahan(d.b, me)) throw dilarang("Bahan ini tidak boleh dipadam.");
    if (d.b.status === "draf") await buangDraf(c.env, d.b);
    // Padam lembut: fail kekal dalam storan untuk tujuan audit.
    else await c.env.DB.prepare("UPDATE bahan SET deleted_at = ?, updated_at = ? WHERE id = ?").bind(sekarang(), sekarang(), d.b.id).run();
    await c.env.DB.batch([auditStmt(c.env.DB, me.id, "bahan.padam", "bahan", d.b.id, { tajuk: d.b.tajuk, status: d.b.status })]);
    return c.json({ ok: true });
  })

  .post("/:id/lulus", (c) => semak(c, "diluluskan"))
  .post("/:id/tolak", (c) => semak(c, "ditolak"))

  /** Muat turun fail asal (attachment), distrim dari R2. */
  .get("/:id/muat-turun", async (c) => {
    const me = penggunaWajib(c);
    const d = await cari(c, c.req.param("id"), me);
    if (d.b.status === "draf") throw tidakJumpa();
    const kini = sekarang();
    await c.env.DB.batch([
      ...rekodAkses(c.env.DB, d.b.id, me.id, "muat_turun", kini),
      ...(d.b.status === "diluluskan" ? [auditStmt(c.env.DB, me.id, "bahan.muat_turun", "bahan", d.b.id, { tajuk: d.b.tajuk })] : []),
    ]);
    return hidangFail(c.req.raw, c.env.BAHAN, d.b.storage_key, { mime: d.b.mime, nama: namaMuatTurun(d.b), muatTurun: true });
  })

  /** Paparan dalam pelayar (gambar / video dengan Range / PDF). */
  .get("/:id/fail", async (c) => {
    const me = penggunaWajib(c);
    const d = await cari(c, c.req.param("id"), me);
    if (d.b.status === "draf") throw tidakJumpa();
    return hidangFail(c.req.raw, c.env.BAHAN, d.b.preview_key ?? d.b.storage_key, {
      mime: d.b.preview_key ? "video/mp4" : d.b.mime, nama: namaMuatTurun(d.b),
    });
  })

  .get("/:id/thumbnail", async (c) => {
    const me = penggunaWajib(c);
    const d = await cari(c, c.req.param("id"), me);
    if (d.b.status === "draf" || !d.b.thumbnail_key) throw tidakJumpa();
    return hidangFail(c.req.raw, c.env.BAHAN, d.b.thumbnail_key, { mime: "image/jpeg", cache: "private, max-age=86400" });
  })

  // ── Upload ────────────────────────────────────────────────────────────────

  /** Status upload (untuk sambung semula): bahagian yang sudah diterima. */
  .get("/:id/upload", async (c) => {
    const d = await drafSendiri(c, c.req.param("id"), penggunaWajib(c));
    const selesai = d.upload_id
      ? (await c.env.DB.prepare("SELECT bahagian, saiz FROM bahan_bahagian WHERE bahan_id = ? ORDER BY bahagian").bind(d.id)
        .all<{ bahagian: number; saiz: number }>()).results
      : [];
    return c.json({ upload: pelanUpload(c, d), selesai });
  })

  /** URL untuk setiap bahagian (same-origin: dihantar melalui Worker ke R2). */
  .post("/:id/upload/url", async (c) => {
    const d = await drafSendiri(c, c.req.param("id"), penggunaWajib(c));
    const url = (n: number) => `/api/bahan/${d.id}/upload/bahagian?partNumber=${n}`;
    if (!d.upload_id) return c.json({ data: [{ bahagian: 1, url: url(1) }] });
    const bil = bilBahagian(c.env, d.saiz);
    const { bahagian } = sahkan(z.object({
      bahagian: z.array(intL().pipe(z.number().min(1).max(bil, { error: `Bahagian mesti antara 1 dan ${bil}.` })), { error: "Senarai bahagian diperlukan." })
        .min(1).max(50),
    }), await badanJson(c));
    return c.json({ data: [...new Set(bahagian)].map((n) => ({ bahagian: n, url: url(n) })) });
  })

  /** Terima satu bahagian (atau seluruh fail kecil) dan strim terus ke R2. */
  .put("/:id/upload/bahagian", async (c) => {
    const d = await drafSendiri(c, c.req.param("id"), penggunaWajib(c));
    const n = Number(c.req.query("partNumber") ?? "1");
    const bil = d.upload_id ? bilBahagian(c.env, d.saiz) : 1;
    if (!Number.isInteger(n) || n < 1 || n > bil) throw new RalatHttp(400, { error: "bahagian_salah", message: "Nombor bahagian tidak sah." });
    const panjang = d.upload_id ? saizBahagianKe(c.env, d.saiz, n) : d.saiz;
    const { readable, paip } = badanTetap(c.req.raw, panjang);
    try {
      if (!d.upload_id) {
        await c.env.BAHAN.put(d.storage_key, readable, { httpMetadata: { contentType: d.mime } });
      } else {
        const p = await c.env.BAHAN.resumeMultipartUpload(d.storage_key, d.upload_id).uploadPart(n, readable);
        await c.env.DB.prepare(
          "INSERT INTO bahan_bahagian (bahan_id, bahagian, etag, saiz) VALUES (?,?,?,?) ON CONFLICT (bahan_id, bahagian) DO UPDATE SET etag = excluded.etag, saiz = excluded.saiz",
        ).bind(d.id, n, p.etag, panjang).run();
      }
    } catch (e) {
      if (e instanceof RalatHttp) throw e;
      console.warn("[bahan] bahagian gagal", d.id, n, String(e));
      throw new RalatHttp(400, { error: "upload_gagal", message: "Bahagian tidak diterima sepenuhnya. Cuba lagi." });
    } finally {
      await paip;
    }
    return c.json({ ok: true, bahagian: n, saiz: panjang });
  })

  /** Thumbnail JPEG + dimensi yang dijana pelayar (Workers tiada FFmpeg/GD). */
  .put("/:id/upload/thumbnail", async (c) => {
    const d = await drafSendiri(c, c.req.param("id"), penggunaWajib(c));
    const q = sahkan(z.object({
      lebar: intL().pipe(z.number().min(1).max(100_000)).nullish(),
      tinggi: intL().pipe(z.number().min(1).max(100_000)).nullish(),
      durasi: z.coerce.number().min(0).max(1_000_000).nullish(),
    }), kueri(c));
    const panjang = Number(c.req.header("content-length") ?? "0");
    if (panjang > HAD_THUMB) throw new RalatHttp(413, { error: "terlalu_besar", message: "Thumbnail terlalu besar." });
    const bait = new Uint8Array(await c.req.arrayBuffer());
    if (!bait.length || bait.length > HAD_THUMB || sniff(bait.subarray(0, 64)) !== "image/jpeg") {
      throw tidakSah("thumbnail", "Thumbnail mesti JPEG.");
    }
    const key = d.storage_key.replace(/\/[^/]+$/, "/thumb.jpg");
    await c.env.BAHAN.put(key, bait, { httpMetadata: { contentType: "image/jpeg" } });
    await c.env.DB.prepare("UPDATE bahan SET thumbnail_key = ?, thumbnail_saiz = ?, lebar = ?, tinggi = ?, durasi = ?, updated_at = ? WHERE id = ?")
      .bind(key, bait.length, q.lebar ?? null, q.tinggi ?? null, q.durasi ?? null, sekarang(), d.id).run();
    return c.json({ ok: true });
  })

  /** Lengkapkan upload: sahkan saiz & kandungan sebenar, hantar untuk kelulusan. */
  .post("/:id/upload/selesai", async (c) => {
    const me = penggunaWajib(c);
    const d = await drafSendiri(c, c.req.param("id"), me);
    const db = c.env.DB;
    const tidakLengkap = (message: string, extra: Record<string, unknown> = {}) =>
      new RalatHttp(409, { error: "upload_incomplete", message, ...extra });

    if (d.upload_id) {
      const parts = (await db.prepare("SELECT bahagian, etag, saiz FROM bahan_bahagian WHERE bahan_id = ? ORDER BY bahagian").bind(d.id)
        .all<{ bahagian: number; etag: string; saiz: number }>()).results;
      const jumlah = bilBahagian(c.env, d.saiz);
      if (parts.length !== jumlah || parts.reduce((s, p) => s + p.saiz, 0) !== d.saiz) {
        throw tidakLengkap("Upload belum lengkap. Cuba sambung semula.", { selesai: parts.length, jumlah });
      }
      try {
        await c.env.BAHAN.resumeMultipartUpload(d.storage_key, d.upload_id)
          .complete(parts.map((p) => ({ partNumber: p.bahagian, etag: p.etag })));
      } catch (e) {
        console.warn("[bahan] complete gagal", d.id, String(e));
        await db.prepare("DELETE FROM bahan_bahagian WHERE bahan_id = ?").bind(d.id).run();
        throw tidakLengkap("Upload belum lengkap. Cuba sambung semula.", { selesai: 0, jumlah });
      }
    }

    const obj = await c.env.BAHAN.get(d.storage_key, { range: { offset: 0, length: 64 } });
    if (!obj || obj.size !== d.saiz) throw tidakLengkap("Fail belum diterima sepenuhnya. Cuba muat naik semula.");
    const sebenar = sniff(new Uint8Array(await obj.arrayBuffer()));

    // Jangan percaya MIME dari pelayar: semak bait pertama fail.
    if (!mimeSepadan(d.jenis as JenisBahan, d.mime, sebenar)) {
      await buangDraf(c.env, { ...d, upload_id: null });
      await db.batch([auditStmt(db, me.id, "bahan.fail_ditolak", "bahan", d.id, { mime: d.mime, sebenar })]);
      throw new RalatHttp(422, { error: "invalid_file", message: "Kandungan fail tidak sepadan dengan jenisnya. Fail telah dibuang." });
    }

    const media = d.mime.startsWith("image/") || d.mime.startsWith("video/") ? (d.thumbnail_key ? "siap" : "gagal") : "tiada";
    const kini = sekarang();
    await db.batch([
      db.prepare("UPDATE bahan SET upload_id = NULL, status = 'menunggu', dihantar_pada = ?, media_status = ?, updated_at = ? WHERE id = ?")
        .bind(kini, media, kini, d.id),
      db.prepare("DELETE FROM bahan_bahagian WHERE bahan_id = ?").bind(d.id),
      auditStmt(db, me.id, "bahan.muat_naik", "bahan", d.id, { tajuk: d.tajuk, jenis: d.jenis, saiz: d.saiz }),
    ]);
    return c.json({ data: await butiran(c, d.id, me) });
  })

  /** Batal upload (draf): buang bahagian yang sudah dimuat naik. */
  .delete("/:id/upload", async (c) => {
    await buangDraf(c.env, await drafSendiri(c, c.req.param("id"), penggunaWajib(c)));
    return c.json({ ok: true });
  });

/** Senarai fail bahan diluluskan bagi satu event — ZIP dibina dalam pelayar (Worker percuma: had CPU 10 ms). */
export async function senaraiZipEvent(c: Ctx) {
  const me = penggunaWajib(c);
  const db = c.env.DB;
  const [lihat, nilai] = syaratLihat(me);
  const ev = await db.prepare(`SELECT e.id, e.nama FROM events e WHERE e.id = ? AND e.cawangan_id = ? AND ${lihat}`)
    .bind(c.req.param("id")!, cawanganDari(me, c.env), ...nilai).first<{ id: string; nama: string }>();
  const items = ev
    ? (await db.prepare(`SELECT id, tajuk, nama_fail, jenis, mime, saiz FROM bahan WHERE event_id = ? AND status = 'diluluskan'
        AND deleted_at IS NULL ORDER BY tarikh, created_at`).bind(ev.id)
      .all<{ id: string; tajuk: string; nama_fail: string; jenis: string; mime: string; saiz: number }>()).results
    : [];
  if (!ev || !items.length) throw new RalatHttp(404, { error: "not_found", message: "Tiada bahan diluluskan untuk event ini." });

  const kini = sekarang();
  await db.batch([
    auditStmt(db, me.id, "bahan.zip", "event", ev.id, { nama: ev.nama, bil: items.length }),
    ...items.flatMap((b) => rekodAkses(db, b.id, me.id, "zip", kini)),
  ]);
  const guna = new Set<string>();
  const fail = items.map((b) => {
    let nama = namaMuatTurun(b);
    const titik = nama.lastIndexOf(".");
    for (let i = 2; guna.has(nama.toLowerCase()); i++) nama = `${nama.slice(0, titik).replace(/ \(\d+\)$/, "")} (${i})${nama.slice(titik)}`;
    guna.add(nama.toLowerCase());
    return { nama, url: `/api/bahan/${b.id}/fail`, saiz: b.saiz };
  });
  const slug = ev.nama.normalize("NFKD").replace(/[̀-ͯ]/g, "").toLowerCase().replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "").slice(0, 80) || "event";
  return c.json({ data: { nama: `${slug}-bahan.zip`, fail } });
}

/** Ringkasan storan (penyelaras/superadmin). */
export const laluanStoran = new Hono<AppEnv>().get("/", wajibLogin(), peranan("penyelaras", "superadmin"), async (c) =>
  c.json({ data: await ringkasanStoran(c.env) }));

/** Cron 03:00 MYT: buang draf yang upload-nya tidak disiapkan (72 jam). */
export async function bersihDraf(env: Env, kiniMs: number) {
  const had = new Date(kiniMs - 72 * 3600 * 1000).toISOString();
  const draf = (await env.DB.prepare(
    "SELECT id, storage_key, upload_id, saiz, mime, jenis, tajuk, thumbnail_key FROM bahan WHERE status = 'draf' AND created_at < ? LIMIT 200",
  ).bind(had).all<Draf>()).results;
  for (const d of draf) await buangDraf(env, d);
  return draf.length;
}
