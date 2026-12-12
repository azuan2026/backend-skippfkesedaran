import { env } from "cloudflare:workers";
import { describe, expect, it } from "vitest";
import { tetapMasa } from "../src/lib/asas";
import { jalankanJadual } from "../src/lib/cron";
import { Klien, buatBahan, buatEvent, buatPengguna, db, idRujukan, notifikasi } from "./bantu";

/**
 * Port SlideTest (bahagian pelayan). Penjanaan .pptx kini dalam pelayar (diuji E2E fasa3-slide); di sini:
 * skop event, calon media, data penjana, terima fail, muat turun, akses, tema, had serentak, bersih & kuota.
 */

const MYT = (s: string) => new Date(`${s.replace(" ", "T")}:00+08:00`).toISOString();
const PPTX = new Uint8Array([0x50, 0x4b, 0x03, 0x04, ...new TextEncoder().encode("ppt/presentation.xml")]);
const PNG = new Uint8Array([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0, 0, 0, 13]);

async function sediakan() {
  const admin = await buatPengguna({ roles: ["superadmin"] });
  const ali = await buatPengguna({ name: "Ali", roles: ["pegawai"] });
  const abu = await buatPengguna({ name: "Abu", roles: ["pegawai"] });
  return {
    ali, kAdmin: await new Klien().sebagai(admin.email), kAli: await new Klien().sebagai(ali.email), kAbu: await new Klien().sebagai(abu.email),
  };
}

async function event(pic: string, nama: string, mulaMyt: string, status = "selesai", jenis = "Pameran", daerah = "Kuantan") {
  const mula = MYT(mulaMyt);
  const id = await buatEvent({
    nama, jenis_event_id: await idRujukan("jenis_event", jenis), daerah_id: await idRujukan("daerah", daerah), tempat: "Dewan Orang Ramai",
    mula, tamat: new Date(Date.parse(mula) + 3 * 3600000).toISOString(), status, pic_id: pic, dicipta_oleh: pic,
  });
  await db().prepare("INSERT INTO event_pegawai (event_id, user_id) VALUES (?, ?)").bind(id, pic).run();
  if (status === "selesai") {
    await db().prepare("INSERT INTO event_laporan (event_id, peserta_sebenar, ringkasan, dihantar_oleh, created_at, updated_at) VALUES (?,?,?,?,?,?)")
      .bind(id, 120, "Program berjalan lancar.", pic, mula, mula).run();
  }
  return id;
}

const gambar = (ev: string, pic: string, i: number, o: Record<string, unknown> = {}) => buatBahan({
  event_id: ev, tajuk: `Bahan ${i}`, jenis: "gambar", tarikh: `2026-11-${String(10 + (i % 10)).padStart(2, "0")}`, status: "diluluskan",
  storage_key: `bahan/${ev}/${i}`, dimuat_naik_oleh: pic, ...o,
});

const hantarFail = (k: Klien, id: string, bait = PPTX, slide = 5) => k.req("PUT", `/api/slide/${id}/fail`, {
  body: bait, headers: { "content-type": "application/octet-stream", "content-length": String(bait.length), "x-bilangan-slide": String(slide) },
});

describe("slide", () => {
  it("laporan bulanan: mod julat (Selesai sahaja), data penjana, terima fail, muat turun & akses", async () => {
    const { ali, kAli, kAbu } = await sediakan();
    const ids: string[] = [];
    for (let i = 1; i <= 12; i++) ids.push(await event(ali.id, `Pameran Farmasi ${i}`, `2026-11-${String(i).padStart(2, "0")} 09:00`, "selesai", "Pameran", i % 2 ? "Kuantan" : "Bentong"));
    for (const [n, e] of ids.entries()) for (let i = 1; i <= (n === 0 ? 7 : 3); i++) await gambar(e, ali.id, n * 10 + i);
    await buatBahan({ event_id: ids[0], tajuk: "Video", jenis: "video", mime: "video/mp4", saiz: 2048, status: "diluluskan", dimuat_naik_oleh: ali.id });
    await event(ali.id, "Belum lapor", "2026-11-20 09:00", "diluluskan"); // mod julat: Selesai sahaja
    await event(ali.id, "Bulan lain", "2026-10-20 09:00");

    const res = await kAli.post("/api/slide", { tajuk: "Laporan Aktiviti Kesedaran November 2026", mod: "julat", dari: "2026-11-01", hingga: "2026-11-30" });
    expect(res.status, JSON.stringify(res.body)).toBe(202);
    expect(res.body.data).toMatchObject({ status: "diproses", mod: "julat", bilanganEvent: 12, dari: "2026-11-01", hingga: "2026-11-30" });
    const id = res.body.data.id;

    const d = (await kAli.get(`/api/slide/${id}/data`)).body.data;
    expect(d.events).toHaveLength(12);
    expect(d.events.map((e: { nama: string }) => e.nama)).not.toContain("Belum lapor");
    expect(d.events[1]).toMatchObject({ nama: "Pameran Farmasi 2", daerah: "Bentong", tempat: "Dewan Orang Ramai", jenis: "Pameran", pic: "Ali",
      laporan: { peserta: 120, ringkasan: "Program berjalan lancar." } });
    // Pilihan automatik: 4 gambar/poster pertama setiap event, tanpa video
    expect(d.events[0].media).toHaveLength(4);
    expect(d.events[0].media.every((m: { jenis: string }) => m.jenis === "gambar")).toBe(true);
    expect(d.events[0].media[0].url).toMatch(/^\/api\/bahan\/[0-9a-z]+\/fail$/);
    expect(d.tema).toEqual({ warnaUtama: "#0D3B36", warnaAksen: "#0F7B5A", organisasi: "Cawangan Penguatkuasaan Farmasi Pahang", logoUrl: null });
    expect(d.parameter).toEqual({ mod: "julat", dari: "2026-11-01", hingga: "2026-11-30", video: true, statistik: true });
    expect((await kAbu.get(`/api/slide/${id}/data`)).status).toBe(404);

    // Belum siap → 409; fail bukan ZIP ditolak
    expect((await kAli.get(`/api/slide/${id}/muat-turun`)).status).toBe(409);
    expect((await hantarFail(kAli, id, new TextEncoder().encode("bukan pptx"))).status).toBe(422);
    expect((await hantarFail(kAbu, id)).status).toBe(404);

    const siap = await hantarFail(kAli, id, PPTX, 17);
    expect(siap.status, JSON.stringify(siap.body)).toBe(200);
    expect(siap.body.data).toMatchObject({ status: "siap", bilanganSlide: 17, saiz: PPTX.length });
    expect((await hantarFail(kAli, id)).status).toBe(409); // sekali sahaja
    expect((await notifikasi(ali.id, "SlideSiap"))[0]!.subjek).toContain("Slide siap: Laporan Aktiviti Kesedaran November 2026");

    const dl = await kAli.get(`/api/slide/${id}/muat-turun`);
    expect(dl.status).toBe(200);
    expect(dl.headers.get("content-disposition")).toContain("Laporan Aktiviti Kesedaran November 2026.pptx");
    expect(dl.bait).toEqual(PPTX);
    // Pengguna lain tak boleh lihat/muat turun
    expect((await kAbu.get(`/api/slide/${id}/muat-turun`)).status).toBe(404);
    expect((await kAbu.get("/api/slide")).body.data).toHaveLength(0);
    expect((await kAli.get("/api/slide")).body.data[0]).toMatchObject({ id, status: "siap" });

    const storan = await env.BAHAN.head(`slide/${id}.pptx`);
    expect(storan?.size).toBe(PPTX.length);
    expect((await kAli.req("DELETE", `/api/slide/${id}`)).status).toBe(204);
    expect(await env.BAHAN.head(`slide/${id}.pptx`)).toBeNull();
  });

  it("pilih event & gambar tertentu; video kecil boleh dibenam, video besar jadi pautan; event cadangan ditolak", async () => {
    const { ali, kAli, kAbu } = await sediakan();
    const e = await event(ali.id, "Ceramah Ubat Tradisional", "2026-11-05 09:00", "diluluskan", "Ceramah");
    await gambar(e, ali.id, 1);
    const g2 = await gambar(e, ali.id, 2, { thumbnail_key: "t" });
    const v = await gambar(e, ali.id, 3, { jenis: "video", mime: "video/mp4", saiz: 2048 });
    const besar = await gambar(e, ali.id, 4, { jenis: "video", mime: "video/mp4", saiz: 80 * 1024 * 1024 });
    const cadangan = await event(ali.id, "Cadangan", "2026-11-06 09:00", "cadangan");

    const calon = await kAli.post("/api/slide/calon", { mod: "event", eventIds: [e] });
    expect(calon.status).toBe(200);
    const media = calon.body.data[0].media as { id: string; bolehBenam: boolean; thumbUrl: string | null }[];
    expect(media).toHaveLength(4);
    expect(media.find((m) => m.id === v)!.bolehBenam).toBe(true);
    expect(media.find((m) => m.id === besar)!.bolehBenam).toBe(false);
    expect(media.find((m) => m.id === g2)!.thumbUrl).toBe(`/api/bahan/${g2}/thumbnail`);
    expect(calon.body.data[0].tarikh).toBe("5 Nov 2026, 9:00 pagi – 12:00 petang");

    const res = await kAli.post("/api/slide", { tajuk: "Ceramah", mod: "event", eventIds: [e], bahanIds: [g2, v, besar, "tiada"], video: false });
    expect(res.status).toBe(202);
    const d = (await kAli.get(`/api/slide/${res.body.data.id}/data`)).body.data;
    expect(d.events[0].media.map((m: { id: string }) => m.id).sort()).toEqual([g2, v, besar].sort());
    expect(d.parameter.video).toBe(false);
    expect(d.videoMax).toBe(50 * 1024 * 1024);

    // Event cadangan (belum diluluskan) tidak boleh dijadikan slide
    const r = await kAbu.post("/api/slide", { tajuk: "x", mod: "event", eventIds: [cadangan] });
    expect(r.status).toBe(422);
    expect(r.body.errors.eventIds).toBeTruthy();
    // Senarai event pilihan: Diluluskan/Selesai sahaja, dengan bilangan bahan
    const ev = await kAli.get("/api/slide/event?q=ceramah");
    expect(ev.body.data).toHaveLength(1);
    expect(ev.body.data[0]).toMatchObject({ id: e, status: "diluluskan", bilanganBahan: 4, peserta: null });
  });

  it("tema slide: superadmin urus warna & logo; pegawai hanya baca; tema dihantar kepada penjana", async () => {
    const { ali, kAdmin, kAli } = await sediakan();
    expect((await kAli.put("/api/slide/tema", { warnaUtama: "#112233", warnaAksen: "#445566", organisasi: "X" })).status).toBe(403);
    let r = await kAdmin.put("/api/slide/tema", { warnaUtama: "merah", warnaAksen: "#445566", organisasi: "X" });
    expect(r.status).toBe(422);
    expect(r.body.errors.warnaUtama).toEqual(["Warna mesti dalam format #RRGGBB."]);
    r = await kAdmin.put("/api/slide/tema", { warnaUtama: "#112233", warnaAksen: "#aabbcc", organisasi: "JKN Pahang" });
    expect(r.status).toBe(200);
    expect(r.body.data).toMatchObject({ warnaUtama: "#112233", warnaAksen: "#AABBCC" });

    const form = new FormData();
    form.append("logo", new File([PNG], "logo.png", { type: "image/png" }));
    r = await kAdmin.req("POST", "/api/slide/tema/logo", { body: form });
    expect(r.status, JSON.stringify(r.body)).toBe(200);
    const bukan = new FormData();
    bukan.append("logo", new File(["<svg/>"], "logo.png", { type: "image/png" }));
    expect((await kAdmin.req("POST", "/api/slide/tema/logo", { body: bukan })).status).toBe(422);
    expect((await kAli.req("POST", "/api/slide/tema/logo", { body: form })).status).toBe(403);

    const t = await kAli.get("/api/slide/tema");
    expect(t.body.data.organisasi).toBe("JKN Pahang");
    expect(t.body.data.logoUrl).toMatch(/^\/api\/slide\/tema\/logo\?v=/);
    const logo = await kAli.get(t.body.data.logoUrl);
    expect(logo.status).toBe(200);
    expect(logo.headers.get("content-type")).toBe("image/png");
    expect((await kAli.get("/api/storan")).status).toBe(403);
    expect((await kAdmin.get("/api/storan")).body.data.guna).toBe(PNG.length);

    const e = await event(ali.id, "Pameran", "2026-11-05 09:00");
    const job = (await kAli.post("/api/slide", { tajuk: "T", mod: "event", eventIds: [e] })).body.data;
    expect((await kAli.get(`/api/slide/${job.id}/data`)).body.data.tema).toMatchObject({ warnaUtama: "#112233", organisasi: "JKN Pahang" });

    expect((await kAdmin.req("DELETE", "/api/slide/tema/logo")).body.data.logoUrl).toBeNull();
  });

  it("had serentak & pengesahan; job terhenti (tab ditutup) dibebaskan selepas 30 minit", async () => {
    const { ali, kAli } = await sediakan();
    const e = await event(ali.id, "Pameran", "2026-11-05 09:00");
    let r = await kAli.post("/api/slide", { mod: "event", eventIds: [e] });
    expect(r.body.errors.tajuk).toEqual(["Nyatakan tajuk slide."]);
    r = await kAli.post("/api/slide", { tajuk: "T", mod: "julat", dari: "2026-11-30", hingga: "2026-11-01" });
    expect(r.body.errors.hingga).toEqual(["Tarikh akhir mesti selepas tarikh mula."]);
    r = await kAli.post("/api/slide", { tajuk: "T", mod: "event", eventIds: [] });
    expect(r.body.errors.eventIds).toEqual(["Pilih sekurang-kurangnya satu event."]);
    r = await kAli.post("/api/slide", { tajuk: "T", mod: "julat", dari: "2026-01-01", hingga: "2026-01-31" });
    expect(r.status).toBe(422);
    expect(r.body.error).toBe("tiada_event");

    const ids: string[] = [];
    for (let i = 0; i < 3; i++) {
      const j = await kAli.post("/api/slide", { tajuk: "T", mod: "event", eventIds: [e] });
      expect(j.status).toBe(202);
      ids.push(j.body.data.id);
    }
    expect((await kAli.post("/api/slide", { tajuk: "T", mod: "event", eventIds: [e] })).status).toBe(429);
    expect((await kAli.req("DELETE", `/api/slide/${ids[0]}`)).status).toBe(409); // sedang dijana

    // Pelayar laporkan kegagalan → slot dibebaskan
    const g = await kAli.post(`/api/slide/${ids[0]}/gagal`, { ralat: "Gambar tidak dapat dibaca." });
    expect(g.body.data).toMatchObject({ status: "gagal", ralat: "Gambar tidak dapat dibaca." });
    expect((await kAli.post("/api/slide", { tajuk: "T", mod: "event", eventIds: [e] })).status).toBe(202);

    // 31 minit kemudian: job "diproses" dianggap terhenti
    tetapMasa(new Date(Date.now() + 31 * 60 * 1000));
    const k2 = await new Klien().sebagai(ali.email ?? "");
    const senarai = (await k2.get("/api/slide")).body.data as { status: string; ralat: string | null }[];
    expect(senarai.filter((j) => j.status === "gagal")).toHaveLength(4);
    expect(senarai.find((j) => j.ralat?.includes("terhenti"))).toBeTruthy();
    expect((await k2.post("/api/slide", { tajuk: "T", mod: "event", eventIds: [e] })).status).toBe(202);
  });

  it("slide:bersih buang fail slide melebihi 30 hari; slide tidak disimpan bila storan penuh", async () => {
    const { ali, kAli } = await sediakan();
    const kini = Date.parse("2026-12-10T00:00:00Z");
    const buat = async (id: string, tajuk: string, hari: number) => {
      const t = new Date(kini - hari * 86400000).toISOString();
      await db().prepare(`INSERT INTO slide_jobs (id, cawangan_id, user_id, tajuk, parameter, status, output_key, saiz, created_at, updated_at)
        VALUES (?, 'cpf-pahang', ?, ?, '{"mod":"event"}', 'siap', ?, 1, ?, ?)`).bind(id, ali.id, tajuk, `slide/${id}.pptx`, t, t).run();
      await env.BAHAN.put(`slide/${id}.pptx`, "x");
    };
    await buat("lama01", "Lama", 31);
    await buat("baru01", "Baru", 2);
    await jalankanJadual(env, new Date("2026-12-09T19:00:00Z")); // 03:00 MYT
    expect(await db().prepare("SELECT id FROM slide_jobs ORDER BY id").all()).toMatchObject({ results: [{ id: "baru01" }] });
    expect(await env.BAHAN.head("slide/lama01.pptx")).toBeNull();
    expect(await env.BAHAN.head("slide/baru01.pptx")).not.toBeNull();
    await env.BAHAN.delete("slide/baru01.pptx");

    // Storan penuh: job gagal dengan mesej jelas, tiada fail disimpan
    tetapMasa(null);
    const k = await new Klien().sebagai(ali.email ?? "");
    const e = await event(ali.id, "Ceramah Kuantan", "2026-11-03 09:00");
    const id = (await k.post("/api/slide", { tajuk: "Penuh", mod: "julat", dari: "2026-11-01", hingga: "2026-11-30" })).body.data.id;
    const r = await k.req("PUT", `/api/slide/${id}/fail`, {
      body: PPTX, headers: { "content-length": String(PPTX.length), "x-bilangan-slide": "3" }, env: { STORAN_KUOTA_GB: String(1 / 1024 ** 3) },
    });
    expect(r.status).toBe(422);
    expect(r.body.data.status).toBe("gagal");
    expect(r.body.data.ralat).toContain("Storan platform penuh");
    expect(await env.BAHAN.head(`slide/${id}.pptx`)).toBeNull();
    void kAli;
    void e;
  });
});
