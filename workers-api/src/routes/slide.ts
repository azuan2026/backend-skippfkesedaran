import { Hono } from "hono";
import { z } from "zod";
import { kiniMs, sekarang, ulid } from "../lib/asas";
import { auditStmt } from "../lib/audit";
import { cawanganDari, syaratLihat } from "../lib/event";
import { RalatHttp, badanJson, kueri, ralatSah, sahkan } from "../lib/http";
import { suka } from "../lib/inventori";
import type { AppEnv, Ctx, Pengguna } from "../lib/jenis";
import { iso, julat, mulaHariMyt, tambahHari } from "../lib/masa";
import { kepada } from "../lib/notifikasi";
import { ralatZod } from "../lib/sah";
import { penggunaWajib, peranan, wajibLogin } from "../lib/sesi";
import { hidangFail, semakKuota, sniff } from "../lib/storan";

/**
 * Jana slide (setara SlideController + JanaSlide). Workers tiada pemproses imej/pptx, jadi pelayar menjana
 * fail .pptx daripada `GET /:id/data` dan memuat naiknya ke `PUT /:id/fail`; pelayan menyimpan status & fail.
 */

const MAKS_EVENT = 60;
const MAKS_SERENTAK = 3;
const AUTO_GAMBAR = 4;
export const VIDEO_MAX = 50 * 1024 * 1024;
/** Had badan permintaan Workers Free ialah 100 MB. */
export const HAD_PPTX = 95 * 1024 * 1024;
/** Job "diproses" lebih lama daripada ini dianggap terhenti (tab ditutup sebelum siap). */
const TERHENTI_MS = 30 * 60 * 1000;
const SIMPAN_HARI = 30;
const MIME_PPTX = "application/vnd.openxmlformats-officedocument.presentationml.presentation";
const TEMA_LALAI = { warna_utama: "#0D3B36", warna_aksen: "#0F7B5A", organisasi: "Cawangan Penguatkuasaan Farmasi Pahang" };

const tidakJumpa = () => new RalatHttp(404, { error: "not_found", message: "Slide tidak dijumpai." });
const caw = (c: Ctx, me: Pengguna) => cawanganDari(me, c.env);
const frontend = (c: Ctx) => String(c.env.FRONTEND_URL).replace(/\/$/, "");

type BarisJob = {
  id: string; cawangan_id: string; user_id: string; tajuk: string; parameter: string; status: string; ralat: string | null;
  output_key: string | null; saiz: number | null; bilangan_slide: number | null; tempoh_ms: number | null;
  selesai_pada: string | null; created_at: string;
};
type Param = { mod: string; eventIds?: string[]; dari?: string; hingga?: string; bahanIds?: string[]; video?: boolean; statistik?: boolean };

function jobKeApi(j: BarisJob) {
  const p = JSON.parse(j.parameter) as Param;
  return {
    id: j.id,
    tajuk: j.tajuk,
    status: j.status,
    ralat: j.ralat,
    mod: p.mod,
    bilanganEvent: (p.eventIds ?? []).length,
    dari: p.dari ?? null,
    hingga: p.hingga ?? null,
    saiz: j.saiz,
    bilanganSlide: j.bilangan_slide,
    tempohMs: j.tempoh_ms,
    createdAt: iso(j.created_at),
    selesaiPada: iso(j.selesai_pada),
  };
}

const terhenti = (j: { status: string; created_at: string }) =>
  (j.status === "diproses" || j.status === "menunggu") && Date.parse(j.created_at) < kiniMs() - TERHENTI_MS;

/** Tanda job terhenti sebagai gagal (dipanggil semasa senarai/cipta — tiada cron diperlukan). */
function tandaTerhenti(db: D1Database, userId: string) {
  return db.prepare(`UPDATE slide_jobs SET status = 'gagal', ralat = ?, updated_at = ?
    WHERE user_id = ? AND status IN ('menunggu','diproses') AND created_at < ?`)
    .bind("Penjanaan terhenti (tab pelayar ditutup sebelum siap). Sila jana semula.", sekarang(), userId,
      new Date(kiniMs() - TERHENTI_MS).toISOString());
}

async function cariJob(c: Ctx, id: string, me: Pengguna) {
  const j = await c.env.DB.prepare("SELECT * FROM slide_jobs WHERE id = ? AND user_id = ?").bind(id, me.id).first<BarisJob>();
  if (!j) throw tidakJumpa();
  return j;
}

const namaPptx = (tajuk: string) => `${(tajuk.replace(/[\\/:*?"<>|]+/g, "-") || "slide").slice(0, 120)}.pptx`;

// ── Skop event (mod event / julat) ─────────────────────────────────────────────

type BarisEventSlide = {
  id: string; nama: string; status: string; mula: string; tamat: string; daerah_id: number; tempat: string | null;
  je_nama: string | null; d_nama: string | null; l_nama: string | null; pic_name: string | null;
  peserta_sebenar: number | null; ringkasan: string | null;
};

const YMD = /^\d{4}-\d{2}-\d{2}$/;
const ymd = (m: string) => z.string({ error: m }).refine((s) => YMD.test(s) && !Number.isNaN(Date.parse(`${s}T00:00:00Z`)), { error: m });

function sahSkop(body: Record<string, unknown>, errors: Record<string, string[]>) {
  const r = z.object({
    mod: z.enum(["event", "julat"], { error: "Pilih mod slide." }),
    eventIds: z.array(z.string(), { error: "Pilih sekurang-kurangnya satu event." })
      .max(MAKS_EVENT, { error: `Maksimum ${MAKS_EVENT} event.` }).nullish(),
    dari: ymd("Tarikh mula tidak sah.").nullish(),
    hingga: ymd("Tarikh akhir tidak sah.").nullish(),
  }).safeParse(body);
  if (!r.success) {
    ralatZod(r.error, errors);
    return null;
  }
  const d = r.data;
  if (d.mod === "event" && !d.eventIds?.length) errors.eventIds = ["Pilih sekurang-kurangnya satu event."];
  if (d.mod === "julat") {
    if (!d.dari) errors.dari = ["Nyatakan tarikh mula."];
    if (!d.hingga) errors.hingga = ["Nyatakan tarikh akhir."];
    else if (d.dari && d.hingga < d.dari) errors.hingga = ["Tarikh akhir mesti selepas tarikh mula."];
  }
  return d;
}

const PILIH_EVENT_SLIDE = `SELECT e.id, e.nama, e.status, e.mula, e.tamat, e.daerah_id, e.tempat,
    je.nama AS je_nama, d.nama AS d_nama, l.nama AS l_nama, p.name AS pic_name, el.peserta_sebenar, el.ringkasan
  FROM events e
  LEFT JOIN jenis_event je ON je.id = e.jenis_event_id
  LEFT JOIN daerah d ON d.id = e.daerah_id
  LEFT JOIN lokasi l ON l.id = e.lokasi_id
  LEFT JOIN users p ON p.id = e.pic_id
  LEFT JOIN event_laporan el ON el.event_id = e.id`;

async function eventSkop(c: Ctx, me: Pengguna, s: NonNullable<ReturnType<typeof sahSkop>>) {
  const [lihat, nilaiLihat] = syaratLihat(me);
  const asas = `e.cawangan_id = ? AND e.status IN ('diluluskan','selesai') AND ${lihat}`;
  if (s.mod === "event") {
    return (await c.env.DB.prepare(`${PILIH_EVENT_SLIDE} WHERE ${asas} AND e.id IN (SELECT value FROM json_each(?)) ORDER BY e.mula`)
      .bind(caw(c, me), ...nilaiLihat, JSON.stringify(s.eventIds ?? [])).all<BarisEventSlide>()).results;
  }
  // Laporan berkala: event Selesai sahaja
  return (await c.env.DB.prepare(`${PILIH_EVENT_SLIDE} WHERE ${asas} AND e.status = 'selesai' AND e.mula >= ? AND e.mula < ?
      ORDER BY e.mula LIMIT ${MAKS_EVENT}`)
    .bind(caw(c, me), ...nilaiLihat, mulaHariMyt(s.dari!).toISOString(), mulaHariMyt(tambahHari(s.hingga!, 1)).toISOString())
    .all<BarisEventSlide>()).results;
}

const eventRingkas = (e: BarisEventSlide, peserta = true) => ({
  id: e.id,
  nama: e.nama,
  status: e.status,
  tarikh: julat(e.mula, e.tamat),
  mula: iso(e.mula),
  peserta: peserta ? e.peserta_sebenar : null,
});

type BarisMedia = {
  id: string; event_id: string; tajuk: string; jenis: string; mime: string; saiz: number; thumbnail_key: string | null; preview_key: string | null;
};

/** Media diluluskan & siap bagi event (gambar, poster, video), ikut tarikh. */
async function mediaEvent(db: D1Database, eventIds: string[], bahanIds: string[] | null) {
  const rows = (await db.prepare(`SELECT id, event_id, tajuk, jenis, mime, saiz, thumbnail_key, preview_key FROM bahan
      WHERE event_id IN (SELECT value FROM json_each(?1)) AND status = 'diluluskan' AND media_status = 'siap' AND deleted_at IS NULL
        AND jenis IN ('gambar','poster','video') ${bahanIds === null ? "" : "AND id IN (SELECT value FROM json_each(?2))"}
      ORDER BY tarikh, created_at`)
    .bind(JSON.stringify(eventIds), ...(bahanIds === null ? [] : [JSON.stringify(bahanIds)])).all<BarisMedia>()).results;
  const ikut = new Map<string, BarisMedia[]>();
  for (const m of rows) {
    if (!ikut.has(m.event_id)) ikut.set(m.event_id, []);
    ikut.get(m.event_id)!.push(m);
  }
  return ikut;
}

const bolehBenam = (m: BarisMedia) => m.jenis === "video" && m.mime === "video/mp4" && m.saiz <= VIDEO_MAX;

// ── Tema ─────────────────────────────────────────────────────────────────────

type BarisTema = { cawangan_id: string; warna_utama: string; warna_aksen: string; organisasi: string; logo_key: string | null; updated_at: string };

async function tema(c: Ctx, cawangan: string) {
  const t = await c.env.DB.prepare("SELECT * FROM slide_tema WHERE cawangan_id = ?").bind(cawangan).first<BarisTema>();
  return {
    warnaUtama: t?.warna_utama ?? TEMA_LALAI.warna_utama,
    warnaAksen: t?.warna_aksen ?? TEMA_LALAI.warna_aksen,
    organisasi: t?.organisasi ?? TEMA_LALAI.organisasi,
    logoUrl: t?.logo_key ? `/api/slide/tema/logo?v=${t.logo_key.split("/").pop()}` : null,
  };
}

const temaJson = async (c: Ctx) => c.json({ data: await tema(c, caw(c, penggunaWajib(c))) });

function upsertTema(db: D1Database, cawangan: string, set: Record<string, unknown>, userId: string) {
  const kini = sekarang();
  const kol = Object.keys(set);
  return db.prepare(`INSERT INTO slide_tema (cawangan_id, ${kol.join(", ")}, dikemaskini_oleh, created_at, updated_at)
      VALUES (?, ${kol.map(() => "?").join(", ")}, ?, ?, ?)
      ON CONFLICT (cawangan_id) DO UPDATE SET ${kol.map((k) => `${k} = excluded.${k}`).join(", ")},
        dikemaskini_oleh = excluded.dikemaskini_oleh, updated_at = excluded.updated_at`)
    .bind(cawangan, ...Object.values(set), userId, kini, kini);
}

const superadmin = peranan("superadmin");

export const laluanSlide = new Hono<AppEnv>()
  .use(wajibLogin())

  .get("/", async (c) => {
    const me = penggunaWajib(c);
    const [, r] = await c.env.DB.batch<BarisJob>([
      tandaTerhenti(c.env.DB, me.id),
      c.env.DB.prepare("SELECT * FROM slide_jobs WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 20").bind(me.id),
    ]);
    return c.json({ data: r!.results.map(jobKeApi) });
  })

  /** Event yang boleh dipilih (Diluluskan / Selesai, boleh dilihat pengguna). */
  .get("/event", async (c) => {
    const me = penggunaWajib(c);
    const f = sahkan(z.object({ q: z.string().max(100).nullish() }), kueri(c));
    const [lihat, nilaiLihat] = syaratLihat(me);
    const rows = (await c.env.DB.prepare(`${PILIH_EVENT_SLIDE.replace("el.ringkasan", `el.ringkasan,
        (SELECT COUNT(*) FROM bahan b WHERE b.event_id = e.id AND b.status = 'diluluskan' AND b.deleted_at IS NULL) AS bilangan_bahan`)}
      WHERE e.cawangan_id = ? AND e.status IN ('diluluskan','selesai') AND ${lihat} ${f.q ? "AND e.nama LIKE ? ESCAPE '\\'" : ""}
      ORDER BY e.mula DESC LIMIT 50`)
      .bind(caw(c, me), ...nilaiLihat, ...(f.q ? [suka(f.q)] : [])).all<BarisEventSlide & { bilangan_bahan: number }>()).results;
    return c.json({ data: rows.map((e) => ({ ...eventRingkas(e, false), bilanganBahan: e.bilangan_bahan })) });
  })

  /** Event & media calon bagi wizard (langkah pilih gambar). */
  .post("/calon", async (c) => {
    const me = penggunaWajib(c);
    const errors: Record<string, string[]> = {};
    const s = sahSkop(await badanJson(c), errors);
    if (!s || Object.keys(errors).length) throw ralatSah(errors);
    const events = await eventSkop(c, me, s);
    const media = await mediaEvent(c.env.DB, events.map((e) => e.id), null);
    return c.json({
      data: events.map((e) => ({
        ...eventRingkas(e),
        media: (media.get(e.id) ?? []).map((m) => ({
          id: m.id,
          tajuk: m.tajuk,
          jenis: m.jenis,
          saiz: m.saiz,
          thumbUrl: m.thumbnail_key ? `/api/bahan/${m.id}/thumbnail` : null,
          bolehBenam: bolehBenam(m),
        })),
      })),
    });
  })

  .post("/", async (c) => {
    const me = penggunaWajib(c);
    const body = await badanJson(c);
    const errors: Record<string, string[]> = {};
    const r = z.object({
      tajuk: z.string({ error: "Nyatakan tajuk slide." }).trim().min(1, { error: "Nyatakan tajuk slide." }).max(200, { error: "Tajuk terlalu panjang." }),
      bahanIds: z.array(z.string()).max(300, { error: "Terlalu banyak bahan dipilih." }).nullish(),
      video: z.boolean().optional(),
      statistik: z.boolean().optional(),
    }).safeParse(body);
    if (!r.success) ralatZod(r.error, errors);
    const s = sahSkop(body, errors);
    if (!r.success || !s || Object.keys(errors).length) throw ralatSah(errors);

    const db = c.env.DB;
    const [, aktif] = await db.batch<{ n: number }>([
      tandaTerhenti(db, me.id),
      db.prepare("SELECT COUNT(*) AS n FROM slide_jobs WHERE user_id = ? AND status IN ('menunggu','diproses')").bind(me.id),
    ]);
    if (aktif!.results[0]!.n >= MAKS_SERENTAK) {
      throw new RalatHttp(429, { error: "terlalu_banyak", message: "Tunggu slide sebelum ini siap dahulu." });
    }
    const events = await eventSkop(c, me, s);
    if (!events.length) {
      throw new RalatHttp(422, { error: "tiada_event", message: "Tiada event dalam pilihan ini.", errors: { eventIds: ["Tiada event dalam pilihan ini."] } });
    }
    const eventIds = events.map((e) => e.id);
    let bahanIds: string[] | undefined;
    if (r.data.bahanIds) {
      bahanIds = (await db.prepare(`SELECT id FROM bahan WHERE id IN (SELECT value FROM json_each(?)) AND event_id IN (SELECT value FROM json_each(?))
          AND status = 'diluluskan'`).bind(JSON.stringify(r.data.bahanIds), JSON.stringify(eventIds)).all<{ id: string }>()).results.map((x) => x.id);
    }
    const param: Param = {
      mod: s.mod, eventIds, ...(s.dari ? { dari: s.dari } : {}), ...(s.hingga ? { hingga: s.hingga } : {}),
      ...(bahanIds ? { bahanIds } : {}), video: r.data.video ?? true, statistik: r.data.statistik ?? true,
    };
    const id = ulid().toLowerCase();
    const kini = sekarang();
    await db.batch([
      db.prepare(`INSERT INTO slide_jobs (id, cawangan_id, user_id, tajuk, parameter, status, created_at, updated_at)
        VALUES (?,?,?,?,?, 'diproses', ?, ?)`).bind(id, caw(c, me), me.id, r.data.tajuk, JSON.stringify(param), kini, kini),
      auditStmt(db, me.id, "slide.jana", "slide", id, { tajuk: r.data.tajuk, event: events.length }),
    ]);
    return c.json({ data: jobKeApi((await cariJob(c, id, me))) }, 202);
  })

  // ── Tema (sebelum /:id) ────────────────────────────────────────────────────

  .get("/tema", temaJson)

  .get("/tema/logo", async (c) => {
    const me = penggunaWajib(c);
    const t = await c.env.DB.prepare("SELECT logo_key FROM slide_tema WHERE cawangan_id = ?").bind(caw(c, me)).first<{ logo_key: string | null }>();
    if (!t?.logo_key) throw new RalatHttp(404, { error: "not_found", message: "Tiada logo." });
    return hidangFail(c.req.raw, c.env.BAHAN, t.logo_key, {
      mime: t.logo_key.endsWith(".png") ? "image/png" : "image/jpeg", cache: "private, max-age=86400",
    });
  })

  .put("/tema", superadmin, async (c) => {
    const me = penggunaWajib(c);
    const hex = (m: string) => z.string({ error: m }).regex(/^#[0-9A-Fa-f]{6}$/, { error: m });
    const d = sahkan(z.object({
      warnaUtama: hex("Warna mesti dalam format #RRGGBB."),
      warnaAksen: hex("Warna mesti dalam format #RRGGBB."),
      organisasi: z.string({ error: "Nyatakan nama organisasi." }).trim().min(1, { error: "Nyatakan nama organisasi." })
        .max(200, { error: "Nama organisasi terlalu panjang." }),
    }), await badanJson(c));
    const cawangan = caw(c, me);
    await c.env.DB.batch([
      upsertTema(c.env.DB, cawangan, { warna_utama: d.warnaUtama.toUpperCase(), warna_aksen: d.warnaAksen.toUpperCase(), organisasi: d.organisasi }, me.id),
      auditStmt(c.env.DB, me.id, "slide.tema", "slide_tema", cawangan, d),
    ]);
    return temaJson(c);
  })

  .post("/tema/logo", superadmin, async (c) => {
    const me = penggunaWajib(c);
    const panjang = Number(c.req.header("content-length") ?? "0");
    if (panjang > 3 * 1024 * 1024) throw ralatSah({ logo: ["Logo maksimum 2 MB."] });
    const form = await c.req.formData().catch(() => null);
    const f = form?.get("logo");
    if (!f || typeof f === "string") throw ralatSah({ logo: ["Pilih fail logo."] });
    if (f.size > 2 * 1024 * 1024) throw ralatSah({ logo: ["Logo maksimum 2 MB."] });
    const bait = new Uint8Array(await f.arrayBuffer());
    const mime = sniff(bait.subarray(0, 64));
    if (mime !== "image/png" && mime !== "image/jpeg") throw ralatSah({ logo: ["Logo mesti PNG atau JPG."] });
    const kuota = await semakKuota(c.env, bait.length);
    if (kuota) throw ralatSah({ logo: [kuota] });
    const cawangan = caw(c, me);
    const lama = await c.env.DB.prepare("SELECT logo_key FROM slide_tema WHERE cawangan_id = ?").bind(cawangan).first<{ logo_key: string | null }>();
    const key = `tema/${cawangan}/logo-${ulid().toLowerCase()}.${mime === "image/png" ? "png" : "jpg"}`;
    await c.env.BAHAN.put(key, bait, { httpMetadata: { contentType: mime } });
    await c.env.DB.batch([
      upsertTema(c.env.DB, cawangan, { logo_key: key, logo_saiz: bait.length }, me.id),
      auditStmt(c.env.DB, me.id, "slide.logo", "slide_tema", cawangan, {}),
    ]);
    if (lama?.logo_key) await c.env.BAHAN.delete(lama.logo_key);
    return temaJson(c);
  })

  .delete("/tema/logo", superadmin, async (c) => {
    const me = penggunaWajib(c);
    const cawangan = caw(c, me);
    const t = await c.env.DB.prepare("SELECT logo_key FROM slide_tema WHERE cawangan_id = ?").bind(cawangan).first<{ logo_key: string | null }>();
    if (t?.logo_key) {
      await c.env.BAHAN.delete(t.logo_key);
      await c.env.DB.prepare("UPDATE slide_tema SET logo_key = NULL, logo_saiz = NULL, updated_at = ? WHERE cawangan_id = ?").bind(sekarang(), cawangan).run();
    }
    return temaJson(c);
  })

  // ── Job ───────────────────────────────────────────────────────────────────

  .get("/:id", async (c) => c.json({ data: jobKeApi(await cariJob(c, c.req.param("id"), penggunaWajib(c))) }))

  /** Semua data yang diperlukan pelayar untuk menjana slide (setara bahagian muat data PenjanaSlide). */
  .get("/:id/data", async (c) => {
    const me = penggunaWajib(c);
    const j = await cariJob(c, c.req.param("id"), me);
    const p = JSON.parse(j.parameter) as Param;
    const events = (await c.env.DB.prepare(`${PILIH_EVENT_SLIDE} WHERE e.cawangan_id = ? AND e.id IN (SELECT value FROM json_each(?)) ORDER BY e.mula`)
      .bind(j.cawangan_id, JSON.stringify(p.eventIds ?? [])).all<BarisEventSlide>()).results;
    const media = await mediaEvent(c.env.DB, events.map((e) => e.id), p.bahanIds ?? null);
    return c.json({
      data: {
        job: jobKeApi(j),
        parameter: { mod: p.mod, dari: p.dari ?? null, hingga: p.hingga ?? null, video: p.video ?? true, statistik: p.statistik ?? true },
        tema: await tema(c, j.cawangan_id),
        frontendUrl: frontend(c),
        videoMax: VIDEO_MAX,
        hadPptx: HAD_PPTX,
        events: events.map((e) => {
          let m = media.get(e.id) ?? [];
          // Pilihan automatik: 4 gambar/poster pertama setiap event (tanpa video)
          if (!p.bahanIds) m = m.filter((x) => x.jenis !== "video").slice(0, AUTO_GAMBAR);
          return {
            id: e.id,
            nama: e.nama,
            jenis: e.je_nama,
            mula: iso(e.mula),
            tamat: iso(e.tamat),
            tarikh: julat(e.mula, e.tamat),
            daerahId: e.daerah_id,
            daerah: e.d_nama,
            tempat: e.l_nama ?? e.tempat,
            pic: e.pic_name,
            laporan: e.peserta_sebenar === null ? null : { peserta: e.peserta_sebenar, ringkasan: e.ringkasan },
            media: m.map((x) => ({
              id: x.id,
              tajuk: x.tajuk,
              jenis: x.jenis,
              mime: x.mime,
              saiz: x.saiz,
              url: `/api/bahan/${x.id}/fail`,
              thumbUrl: x.thumbnail_key ? `/api/bahan/${x.id}/thumbnail` : null,
              bolehBenam: bolehBenam(x),
            })),
          };
        }),
      },
    });
  })

  /** Terima .pptx yang dijana pelayar (badan mentah), strim ke R2 dan tandakan siap. */
  .put("/:id/fail", async (c) => {
    const me = penggunaWajib(c);
    const j = await cariJob(c, c.req.param("id"), me);
    if (j.status !== "diproses") throw new RalatHttp(409, { error: "invalid_state", message: "Slide ini tidak sedang dijana." });
    const saiz = Number(c.req.header("content-length") ?? "0");
    const bil = Number(c.req.header("x-bilangan-slide") ?? "0");
    if (!saiz || !c.req.raw.body) throw ralatSah({ fail: ["Tiada fail slide."] });
    if (saiz > HAD_PPTX) throw ralatSah({ fail: ["Fail slide melebihi 95 MB. Kurangkan video yang dibenam."] });
    const db = c.env.DB;
    const kini = sekarang();
    const gagal = async (ralat: string) => {
      await db.prepare("UPDATE slide_jobs SET status = 'gagal', ralat = ?, selesai_pada = ?, updated_at = ? WHERE id = ?").bind(ralat, kini, kini, j.id).run();
      return c.json({ message: ralat, errors: { fail: [ralat] }, data: jobKeApi(await cariJob(c, j.id, me)) }, 422);
    };
    if (await semakKuota(c.env, saiz)) return gagal("Storan platform penuh: slide tidak dapat disimpan. Hubungi superadmin untuk kosongkan ruang.");
    const key = `slide/${j.id}.pptx`;
    const { readable, writable } = new FixedLengthStream(saiz);
    const paip = c.req.raw.body.pipeTo(writable).catch(() => undefined);
    try {
      await c.env.BAHAN.put(key, readable, { httpMetadata: { contentType: MIME_PPTX } });
    } catch {
      throw new RalatHttp(400, { error: "upload_gagal", message: "Fail slide tidak diterima sepenuhnya. Cuba lagi." });
    } finally {
      await paip;
    }
    const awal = await c.env.BAHAN.get(key, { range: { offset: 0, length: 4 } });
    const b = awal ? new Uint8Array(await awal.arrayBuffer()) : new Uint8Array();
    if (!(b[0] === 0x50 && b[1] === 0x4b && b[2] === 0x03 && b[3] === 0x04)) {
      await c.env.BAHAN.delete(key);
      throw ralatSah({ fail: ["Fail slide tidak sah."] });
    }
    const r = await db.prepare(`UPDATE slide_jobs SET status = 'siap', ralat = NULL, output_key = ?, saiz = ?, bilangan_slide = ?, tempoh_ms = ?,
        selesai_pada = ?, updated_at = ? WHERE id = ? AND status = 'diproses'`)
      .bind(key, saiz, Number.isInteger(bil) && bil > 0 ? bil : null, Math.max(0, kiniMs() - Date.parse(j.created_at)), kini, kini, j.id).run();
    if (!r.meta.changes) {
      await c.env.BAHAN.delete(key);
      throw new RalatHttp(409, { error: "invalid_state", message: "Slide ini tidak sedang dijana." });
    }
    const pemilik = await db.prepare("SELECT id, status FROM users WHERE id = ?").bind(me.id).first<{ id: string; status: string }>();
    await kepada(db, [pemilik], {
      jenis: "SlideSiap",
      subjek: `Slide siap: ${j.tajuk}`,
      baris: [`Slide **${j.tajuk}** (${bil} slide) telah siap dijana.`],
      url: `${frontend(c)}/slide`,
    });
    return c.json({ data: jobKeApi(await cariJob(c, j.id, me)) });
  })

  /** Pelayar gagal menjana: simpan sebab supaya pengguna nampak dalam senarai. */
  .post("/:id/gagal", async (c) => {
    const me = penggunaWajib(c);
    const j = await cariJob(c, c.req.param("id"), me);
    const { ralat } = sahkan(z.object({ ralat: z.string().max(500).nullish() }), await badanJson(c));
    if (j.status === "diproses") {
      const kini = sekarang();
      await c.env.DB.prepare("UPDATE slide_jobs SET status = 'gagal', ralat = ?, selesai_pada = ?, updated_at = ? WHERE id = ?")
        .bind(ralat || "Slide gagal dijana.", kini, kini, j.id).run();
    }
    return c.json({ data: jobKeApi(await cariJob(c, j.id, me)) });
  })

  .get("/:id/muat-turun", async (c) => {
    const j = await cariJob(c, c.req.param("id"), penggunaWajib(c));
    if (j.status !== "siap" || !j.output_key) throw new RalatHttp(409, { error: "belum_siap", message: "Slide belum siap." });
    return hidangFail(c.req.raw, c.env.BAHAN, j.output_key, { mime: MIME_PPTX, nama: namaPptx(j.tajuk), muatTurun: true });
  })

  .delete("/:id", async (c) => {
    const j = await cariJob(c, c.req.param("id"), penggunaWajib(c));
    if (j.status === "diproses" && !terhenti(j)) throw new RalatHttp(409, { error: "diproses", message: "Slide sedang dijana." });
    if (j.output_key) await c.env.BAHAN.delete(j.output_key);
    await c.env.DB.prepare("DELETE FROM slide_jobs WHERE id = ?").bind(j.id).run();
    return c.body(null, 204);
  });

/** Cron 03:00 MYT: buang fail slide melebihi tempoh simpanan (setara slide:bersih). */
export async function bersihSlide(env: Env, kiniMsNow: number) {
  const had = new Date(kiniMsNow - SIMPAN_HARI * 86400000).toISOString();
  const lama = (await env.DB.prepare("SELECT id, output_key FROM slide_jobs WHERE created_at < ? LIMIT 500").bind(had)
    .all<{ id: string; output_key: string | null }>()).results;
  const keys = lama.map((j) => j.output_key).filter((k): k is string => !!k);
  if (keys.length) await env.BAHAN.delete(keys);
  if (lama.length) {
    await env.DB.prepare("DELETE FROM slide_jobs WHERE id IN (SELECT value FROM json_each(?))").bind(JSON.stringify(lama.map((j) => j.id))).run();
  }
  return lama.length;
}

