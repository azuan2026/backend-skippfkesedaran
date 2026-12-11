import { Hono } from "hono";
import { z } from "zod";
import { kini, sekarang, ulid } from "../lib/asas";
import { auditStmt } from "../lib/audit";
import {
  PILIH_EVENT, STATUS_EVENT, bolehBatal, bolehLapor, bolehLihat, bolehSemak, bolehSunting, butiranKeApi,
  cawanganDari, eventKeApi, muatButiran, penyelaras, pertindihan, syaratLihat, type BarisEvent, type ButiranEvent,
} from "../lib/event";
import { RalatHttp, badanJson, kueri, ralatSah, sahkan } from "../lib/http";
import type { AppEnv, Ctx, Pengguna } from "../lib/jenis";
import { keUtc } from "../lib/masa";
import { kepada, keputusanSemakan, tugasanEvent, type Penerima } from "../lib/notifikasi";
import { intL, ralatZod, tarikhL } from "../lib/sah";
import { penggunaWajib, wajibLogin } from "../lib/sesi";

const tidakJumpa = () => new RalatHttp(404, { error: "not_found", message: "Event tidak dijumpai." });
const dilarang = (message: string) => new RalatHttp(403, { error: "forbidden", message });
const frontend = (c: Ctx) => String(c.env.FRONTEND_URL).replace(/\/$/, "");

async function cari(c: Ctx, id: string, me: Pengguna): Promise<ButiranEvent> {
  const b = await muatButiran(c.env.DB, id, cawanganDari(me, c.env));
  if (!b || !bolehLihat(b, me)) throw tidakJumpa();
  return b;
}

async function balasButiran(c: Ctx, id: string, me: Pengguna) {
  const b = (await muatButiran(c.env.DB, id, cawanganDari(me, c.env)))!;
  return butiranKeApi(b, me, sekarang());
}

const BORANG = z.object({
  nama: z.string({ error: "Isi nama event." }).max(200, { error: "Nama terlalu panjang (maks 200 aksara)." }),
  jenisEventId: intL("Pilih jenis event."),
  mula: tarikhL("Isi tarikh dan masa mula."),
  tamat: tarikhL("Isi tarikh dan masa tamat."),
  daerahId: intL("Pilih daerah."),
  lokasiId: intL("Lokasi tidak sah.").nullish(),
  tempat: z.string().max(300, { error: "Nama tempat terlalu panjang." }).nullish(),
  penganjur: z.string().max(300, { error: "Penganjur terlalu panjang." }).nullish(),
  sasaranPeserta: intL("Sasaran peserta mesti nombor.").pipe(z.number().min(0).max(1_000_000)).nullish(),
  barangDiperlukan: z.string().max(2000).nullish(),
  catatan: z.string().max(2000).nullish(),
  picId: z.string({ error: "Pilih pegawai in-charge (PIC)." }),
  pegawaiIds: z.array(z.string(), { error: "Senarai pegawai tidak sah." }).max(50).nullish(),
});
type Borang = z.infer<typeof BORANG>;

/** Sahkan borang event (setara rules Laravel, termasuk semakan `exists`). */
async function sahBorang(c: Ctx): Promise<Borang> {
  const data = await badanJson(c);
  const r = BORANG.safeParse(data);
  const err: Record<string, string[]> = r.success ? {} : ralatZod(r.error);
  const d = (r.success ? r.data : {}) as Partial<Borang>;
  const db = c.env.DB;

  const mula = keUtc(data.mula);
  const tamat = keUtc(data.tamat);
  if (!err.tamat && mula && tamat && !(tamat > mula)) err.tamat = ["Masa tamat mesti selepas masa mula."];
  if (!data.lokasiId && !data.tempat) err.tempat = ["Pilih lokasi atau tulis nama tempat."];
  if (!err.jenisEventId && d.jenisEventId !== undefined
    && !(await db.prepare("SELECT 1 FROM jenis_event WHERE id = ? AND aktif = 1").bind(d.jenisEventId).first())) {
    err.jenisEventId = ["Jenis event tidak sah."];
  }
  if (!err.daerahId && d.daerahId !== undefined && !(await db.prepare("SELECT 1 FROM daerah WHERE id = ?").bind(d.daerahId).first())) {
    err.daerahId = ["Daerah tidak sah."];
  }
  if (!err.lokasiId && d.lokasiId && !(await db.prepare("SELECT 1 FROM lokasi WHERE id = ?").bind(d.lokasiId).first())) {
    err.lokasiId = ["Lokasi tidak sah."];
  }
  const ids = [...new Set([d.picId, ...(d.pegawaiIds ?? [])].filter(Boolean) as string[])];
  if (ids.length) {
    const aktif = new Set((await db.prepare(`SELECT id FROM users WHERE status = 'aktif' AND id IN (${ids.map(() => "?").join(",")})`)
      .bind(...ids).all<{ id: string }>()).results.map((x) => x.id));
    if (d.picId && !err.picId && !aktif.has(d.picId)) err.picId = ["PIC mesti pegawai aktif."];
    (d.pegawaiIds ?? []).forEach((id, i) => {
      if (!aktif.has(id)) err[`pegawaiIds.${i}`] = ["Pegawai terlibat mesti pegawai aktif."];
    });
  }
  if (Object.keys(err).length) throw ralatSah(err);
  return d as Borang;
}

const kolum = (d: Borang) => ({
  nama: d.nama.trim(),
  jenis_event_id: d.jenisEventId,
  mula: d.mula,
  tamat: d.tamat,
  daerah_id: d.daerahId,
  lokasi_id: d.lokasiId ?? null,
  tempat: d.tempat ?? null,
  penganjur: d.penganjur ?? null,
  sasaran_peserta: d.sasaranPeserta ?? null,
  barang_diperlukan: d.barangDiperlukan ?? null,
  catatan: d.catatan ?? null,
  pic_id: d.picId,
});

/** Pegawai bertugas, tanpa PIC (PIC disimpan berasingan). */
const pegawaiTanpaPic = (d: Borang) => [...new Set(d.pegawaiIds ?? [])].filter((x) => x !== d.picId);

function stmtPegawai(db: D1Database, eventId: string, ids: string[]) {
  return [
    db.prepare("DELETE FROM event_pegawai WHERE event_id = ?").bind(eventId),
    ...ids.map((u) => db.prepare("INSERT INTO event_pegawai (event_id, user_id) VALUES (?, ?)").bind(eventId, u)),
  ];
}

/** Maklumkan PIC & pegawai yang baru ditugaskan (bukan pelaku). */
async function maklumTugasan(c: Ctx, id: string, picLama: string | null, pegawaiLama: string[], pelaku: string) {
  const db = c.env.DB;
  const b = await db.prepare(`${PILIH_EVENT} WHERE e.id = ?`).bind(id).first<BarisEvent>();
  if (!b || !["cadangan", "diluluskan"].includes(b.status)) return;
  const ev = { ...b, lokasi_nama: b.l_nama, daerah_nama: b.d_nama };
  if (b.pic_id !== picLama) {
    await kepada(db, [{ id: b.pic_id, status: b.pic_status ?? "" }], tugasanEvent(frontend(c), ev, true), pelaku);
  }
  const baru = (await db.prepare(
    "SELECT u.id, u.status FROM event_pegawai ep JOIN users u ON u.id = ep.user_id WHERE ep.event_id = ?",
  ).bind(id).all<{ id: string; status: string }>()).results.filter((u) => u.id !== b.pic_id && !pegawaiLama.includes(u.id));
  await kepada(db, baru, tugasanEvent(frontend(c), ev, false), pelaku);
}

async function pertindihanUntuk(c: Ctx, id: string) {
  const db = c.env.DB;
  const e = await db.prepare("SELECT cawangan_id, pic_id, mula, tamat FROM events WHERE id = ?").bind(id)
    .first<{ cawangan_id: string; pic_id: string; mula: string; tamat: string }>();
  const peg = (await db.prepare("SELECT user_id FROM event_pegawai WHERE event_id = ?").bind(id).all<{ user_id: string }>())
    .results.map((x) => x.user_id);
  return pertindihan(db, e!.cawangan_id, [e!.pic_id, ...peg], e!.mula, e!.tamat, id);
}

export const laluanEvent = new Hono<AppEnv>()
  .use(wajibLogin())

  /** Senarai: dari/hingga (bertindih julat), status, saya=1, q (nama/tempat). */
  .get("/", async (c) => {
    const me = penggunaWajib(c);
    const q = kueri(c);
    const err: Record<string, string[]> = {};
    const dari = q.dari ? keUtc(q.dari) : null;
    const hingga = q.hingga ? keUtc(q.hingga) : null;
    if (q.dari && !dari) err.dari = ["Tarikh tidak sah."];
    if (q.hingga && !hingga) err.hingga = ["Tarikh tidak sah."];
    if (dari && hingga && !(hingga > dari)) err.hingga = ["Tarikh akhir mesti selepas tarikh mula."];
    if (q.status && !(STATUS_EVENT as readonly string[]).includes(q.status)) err.status = ["Status tidak sah."];
    if (q.saya && q.saya !== "1") err.saya = ["Nilai tidak sah."];
    if (q.q && q.q.length > 200) err.q = ["Carian terlalu panjang."];
    if (Object.keys(err).length) throw ralatSah(err);

    const [lihat, nilaiLihat] = syaratLihat(me);
    const syarat = ["e.cawangan_id = ?", lihat];
    const nilai: unknown[] = [cawanganDari(me, c.env), ...nilaiLihat];
    if (dari) syarat.push("e.tamat > ?"), nilai.push(dari);
    if (hingga) syarat.push("e.mula < ?"), nilai.push(hingga);
    if (q.status) syarat.push("e.status = ?"), nilai.push(q.status);
    if (q.saya === "1") {
      syarat.push("(e.pic_id = ? OR e.dicipta_oleh = ? OR EXISTS (SELECT 1 FROM event_pegawai ep2 WHERE ep2.event_id = e.id AND ep2.user_id = ?))");
      nilai.push(me.id, me.id, me.id);
    }
    if (q.q) {
      const corak = `%${q.q.replace(/[\\%_]/g, (m) => `\\${m}`)}%`;
      syarat.push("(e.nama LIKE ? ESCAPE '\\' OR e.tempat LIKE ? ESCAPE '\\')");
      nilai.push(corak, corak);
    }
    const r = await c.env.DB.prepare(`${PILIH_EVENT} WHERE ${syarat.join(" AND ")} ORDER BY e.mula LIMIT 500`).bind(...nilai).all<BarisEvent>();
    return c.json({ data: r.results.map(eventKeApi) });
  })

  .post("/", async (c) => {
    const me = penggunaWajib(c);
    const d = await sahBorang(c);
    const db = c.env.DB;
    const id = ulid();
    const k = kolum(d);
    const kiniIso = sekarang();
    const lajur = { ...k, id, cawangan_id: cawanganDari(me, c.env), status: "cadangan", dicipta_oleh: me.id, created_at: kiniIso, updated_at: kiniIso };
    await db.batch([
      db.prepare(`INSERT INTO events (${Object.keys(lajur).join(", ")}) VALUES (${Object.keys(lajur).map(() => "?").join(", ")})`)
        .bind(...Object.values(lajur)),
      ...stmtPegawai(db, id, pegawaiTanpaPic(d)).slice(1),
      auditStmt(db, me.id, "event.cipta", "event", id, { nama: k.nama }),
    ]);
    await maklumTugasan(c, id, null, [], me.id);
    return c.json({ data: await balasButiran(c, id, me), pertindihan: await pertindihanUntuk(c, id) }, 201);
  })

  /** Semak pertindihan jadual sebelum simpan (amaran dalam borang). */
  .post("/semak-pertindihan", async (c) => {
    const me = penggunaWajib(c);
    const data = sahkan(
      z.object({
        mula: tarikhL("Isi tarikh dan masa mula."),
        tamat: tarikhL("Isi tarikh dan masa tamat."),
        picId: z.string().nullish(),
        pegawaiIds: z.array(z.string()).max(50).nullish(),
        kecualiId: z.string().nullish(),
      }).refine((x) => x.tamat > x.mula, { error: "Masa tamat mesti selepas masa mula.", path: ["tamat"] }),
      await badanJson(c),
    );
    return c.json({
      data: await pertindihan(c.env.DB, cawanganDari(me, c.env), [data.picId ?? "", ...(data.pegawaiIds ?? [])],
        data.mula, data.tamat, data.kecualiId ?? null),
    });
  })

  .get("/:id", async (c) => {
    const me = penggunaWajib(c);
    const b = await cari(c, c.req.param("id"), me);
    return c.json({ data: butiranKeApi(b, me, sekarang()) });
  })

  .put("/:id", async (c) => {
    const me = penggunaWajib(c);
    const b = await cari(c, c.req.param("id"), me);
    if (!bolehSunting(b.e, me)) throw dilarang("Event ini tidak boleh disunting.");
    const d = await sahBorang(c);
    const db = c.env.DB;
    const hantarSemula = b.e.status === "ditolak";
    const k: Record<string, unknown> = { ...kolum(d), updated_at: sekarang() };
    // Disunting selepas ditolak → dihantar semula untuk semakan.
    if (hantarSemula) Object.assign(k, { status: "cadangan", sebab: null, disemak_oleh: null, disemak_pada: null });
    await db.batch([
      db.prepare(`UPDATE events SET ${Object.keys(k).map((x) => `${x} = ?`).join(", ")} WHERE id = ?`).bind(...Object.values(k), b.e.id),
      ...stmtPegawai(db, b.e.id, pegawaiTanpaPic(d)),
      auditStmt(db, me.id, "event.kemaskini", "event", b.e.id, { nama: k.nama, hantarSemula }),
    ]);
    await maklumTugasan(c, b.e.id, b.e.pic_id, b.pegawai.map((p) => p.id), me.id);
    return c.json({ data: await balasButiran(c, b.e.id, me), pertindihan: await pertindihanUntuk(c, b.e.id) });
  })

  .post("/:id/lulus", (c) => semak(c, "diluluskan"))
  .post("/:id/tolak", (c) => semak(c, "ditolak"))

  .post("/:id/batal", async (c) => {
    const me = penggunaWajib(c);
    const b = await cari(c, c.req.param("id"), me);
    if (!bolehBatal(b.e, me)) throw dilarang("Event ini tidak boleh dibatalkan.");
    const { sebab } = sahkan(
      z.object({ sebab: z.string({ error: "Nyatakan sebab pembatalan." }).max(1000) }),
      await badanJson(c),
    );
    await c.env.DB.batch([
      c.env.DB.prepare("UPDATE events SET status = 'dibatalkan', sebab = ?, updated_at = ? WHERE id = ?").bind(sebab, sekarang(), b.e.id),
      auditStmt(c.env.DB, me.id, "event.batal", "event", b.e.id, { nama: b.e.nama, dari: b.e.status, sebab }),
    ]);
    return c.json({ data: await balasButiran(c, b.e.id, me) });
  })

  .post("/:id/laporan", async (c) => {
    const me = penggunaWajib(c);
    const b = await cari(c, c.req.param("id"), me);
    const kiniIso = sekarang();
    if (!bolehLapor(b.e, me, kiniIso)) {
      throw dilarang(b.e.status === "diluluskan" && b.e.tamat > kiniIso
        ? "Laporan hanya boleh dihantar selepas event tamat."
        : "Anda tidak boleh menghantar laporan untuk event ini.");
    }
    const d = sahkan(
      z.object({
        pesertaSebenar: intL("Isi bilangan peserta.").pipe(z.number().min(0).max(1_000_000)),
        ringkasan: z.string({ error: "Tulis ringkasan event." }).max(5000),
        isu: z.string().max(5000).nullish(),
      }),
      await badanJson(c),
    );
    const db = c.env.DB;
    await db.batch([
      db.prepare("INSERT INTO event_laporan (event_id, peserta_sebenar, ringkasan, isu, dihantar_oleh, created_at, updated_at) VALUES (?,?,?,?,?,?,?)")
        .bind(b.e.id, d.pesertaSebenar, d.ringkasan, d.isu ?? null, me.id, kiniIso, kiniIso),
      db.prepare("UPDATE events SET status = 'selesai', updated_at = ? WHERE id = ?").bind(kiniIso, b.e.id),
      auditStmt(db, me.id, "event.laporan", "event", b.e.id, { nama: b.e.nama, pesertaSebenar: d.pesertaSebenar }),
    ]);
    return c.json({ data: await balasButiran(c, b.e.id, me) });
  });

async function semak(c: Ctx, ke: "diluluskan" | "ditolak") {
  const me = penggunaWajib(c);
  const b = await cari(c, c.req.param("id")!, me);
  if (!penyelaras(me)) throw dilarang("Hanya Penyelaras Kesedaran boleh menyemak event.");
  if (!bolehSemak(b.e, me)) throw new RalatHttp(409, { error: "invalid_state", message: "Event ini bukan lagi cadangan." });
  const sebab = ke === "ditolak"
    ? sahkan(z.object({ sebab: z.string({ error: "Nyatakan sebab penolakan." }).max(1000) }), await badanJson(c)).sebab
    : null;
  const db = c.env.DB;
  const kiniIso = kini().toISOString();
  await db.batch([
    db.prepare("UPDATE events SET status = ?, sebab = ?, disemak_oleh = ?, disemak_pada = ?, updated_at = ? WHERE id = ?")
      .bind(ke, sebab, me.id, kiniIso, kiniIso, b.e.id),
    auditStmt(db, me.id, ke === "diluluskan" ? "event.lulus" : "event.tolak", "event", b.e.id,
      sebab ? { nama: b.e.nama, sebab } : { nama: b.e.nama }),
  ]);
  const pencipta = await db.prepare("SELECT id, status FROM users WHERE id = ?").bind(b.e.dicipta_oleh).first<{ id: string; status: string }>();
  await kepada(db, [pencipta as Penerima], keputusanSemakan(frontend(c), "event", b.e.nama, ke === "diluluskan", sebab,
    `/event/${b.e.id}`, me.name), me.id);
  return c.json({ data: await balasButiran(c, b.e.id, me) });
}

