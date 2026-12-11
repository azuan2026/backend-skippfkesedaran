import { env } from "cloudflare:workers";
import { beforeEach, expect, it } from "vitest";
import { tetapMasa } from "../src/lib/asas";
import { bersihDraf } from "../src/routes/bahan";
import { Klien, buatEvent, buatPengguna, db, idRujukan, kiraAudit } from "./bantu";

/** "JPEG" kecil: cukup untuk semakan magic bytes. */
const jpeg = (n = 2000) => {
  const b = new Uint8Array(n);
  b.set([0xff, 0xd8, 0xff, 0xe0]);
  return b;
};
const mp4 = (n: number) => {
  const b = new Uint8Array(n);
  b.set(new TextEncoder().encode("\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom"));
  return b;
};
const MB = 1024 * 1024;
/** R2 multipart: bahagian minimum 5 MiB. */
const KECIL = { BAHAN_SAIZ_BAHAGIAN_MB: "5" } as Partial<Env>;

let penyelaras: Klien, ali: Klien, siti: Klien;
let aliId: string, sitiId: string, kuantan: number, topik: number;
let payload: (o?: Record<string, unknown>) => Record<string, unknown>;

beforeEach(async () => {
  await buatPengguna({ email: "penyelaras@moh.gov.my", roles: ["penyelaras", "pegawai"] });
  aliId = (await buatPengguna({ email: "ali@moh.gov.my", name: "Ali", roles: ["pegawai"] })).id;
  sitiId = (await buatPengguna({ email: "siti@moh.gov.my", name: "Siti", roles: ["pegawai"] })).id;
  [penyelaras, ali, siti] = (await Promise.all(
    ["penyelaras", "ali", "siti"].map((n) => new Klien().sebagai(`${n}@moh.gov.my`)),
  )) as [Klien, Klien, Klien];
  kuantan = await idRujukan("daerah", "Kuantan");
  topik = await idRujukan("kategori_bahan", "Kosmetik");
  payload = (o = {}) => ({
    tajuk: "Poster Kosmetik Selamat", jenis: "gambar", keterangan: "Gambar booth", tarikh: "2026-12-01",
    daerahId: kuantan, tempat: "East Coast Mall", pegawaiIds: [sitiId], kategoriIds: [topik],
    ...o,
    fail: { nama: "IMG_0001.jpg", saiz: 2000, mime: "image/jpeg", ...(o.fail as object) },
  });
});

/** PUT satu bahagian melalui URL yang diberi API. */
async function hantar(k: Klien, url: string, bait: Uint8Array, e?: Partial<Env>) {
  return k.req("PUT", url, { body: bait, headers: { "content-type": "application/octet-stream" }, env: e });
}

/** Upload penuh (satu bahagian) → status menunggu. */
async function upload(k: Klien, o: Record<string, unknown> = {}, bait = jpeg(), thumb = true) {
  const r = await k.post("/api/bahan", payload({ ...o, fail: { ...(o.fail as object), saiz: bait.length } }));
  expect(r.status, JSON.stringify(r.body)).toBe(201);
  const id = r.body.data.id as string;
  const u = await k.post(`/api/bahan/${id}/upload/url`);
  expect((await hantar(k, u.body.data[0].url, bait)).status).toBe(200);
  if (thumb) expect((await k.req("PUT", `/api/bahan/${id}/upload/thumbnail?lebar=1600&tinggi=1200`, { body: jpeg(500) })).status).toBe(200);
  const s = await k.post(`/api/bahan/${id}/upload/selesai`);
  expect(s.status, JSON.stringify(s.body)).toBe(200);
  return id;
}

it("pegawai muat naik gambar (sekali gus) → menunggu kelulusan + thumbnail", async () => {
  const r = await ali.post("/api/bahan", payload());
  expect(r.status).toBe(201);
  expect(r.body.data).toMatchObject({ status: "draf", kategori: [{ nama: "Kosmetik" }], pegawai: [{ name: "Siti" }] });
  expect(r.body.upload).toMatchObject({ mod: "tunggal", bilBahagian: 1 });
  const id = r.body.data.id;
  const key = (await db().prepare("SELECT storage_key FROM bahan WHERE id = ?").bind(id).first<{ storage_key: string }>())!.storage_key;
  expect(key).toBe(`cpf-pahang/bahan/${id}/asal.jpg`);

  // Belum dimuat naik → tak boleh lengkapkan
  expect((await ali.post(`/api/bahan/${id}/upload/selesai`)).status).toBe(409);
  const u = await ali.post(`/api/bahan/${id}/upload/url`);
  expect(u.body.data).toEqual([{ bahagian: 1, url: `/api/bahan/${id}/upload/bahagian?partNumber=1` }]);
  // Saiz salah ditolak
  expect((await hantar(ali, u.body.data[0].url, jpeg(1999))).status).toBe(400);
  expect((await hantar(ali, u.body.data[0].url, jpeg())).status).toBe(200);
  expect((await ali.req("PUT", `/api/bahan/${id}/upload/thumbnail?lebar=1600&tinggi=1200`, { body: new Uint8Array([1, 2, 3]) })).status).toBe(422);
  expect((await ali.req("PUT", `/api/bahan/${id}/upload/thumbnail?lebar=1600&tinggi=1200`, { body: jpeg(800) })).status).toBe(200);
  const s = await ali.post(`/api/bahan/${id}/upload/selesai`);
  expect(s.body.data).toMatchObject({
    status: "menunggu", media: { status: "siap", lebar: 1600, tinggi: 1200 },
    thumbnailUrl: `/api/bahan/${id}/thumbnail`, lihatUrl: `/api/bahan/${id}/fail`,
  });
  expect(await kiraAudit("bahan.muat_naik")).toBe(1);
  const t = await ali.get(`/api/bahan/${id}/thumbnail`);
  expect(t.status).toBe(200);
  expect(t.headers.get("content-type")).toBe("image/jpeg");
  expect(t.bait.length).toBe(800);
});

it("tanpa thumbnail dari pelayar → media gagal; PDF → tiada", async () => {
  const a = await upload(ali, {}, jpeg(), false);
  expect((await ali.get(`/api/bahan/${a}`)).body.data.media.status).toBe("gagal");
  const pdf = new TextEncoder().encode("%PDF-1.7 ...".padEnd(3000, " "));
  const b = await upload(ali, { jenis: "dokumen", fail: { nama: "a.pdf", mime: "application/pdf" } }, pdf, false);
  expect((await ali.get(`/api/bahan/${b}`)).body.data.media.status).toBe("tiada");
});

it("video besar dimuat naik secara multipart dan boleh disambung", async () => {
  const saiz = 11 * MB;
  const bait = mp4(saiz);
  const r = await ali.post("/api/bahan", payload({ jenis: "video", fail: { nama: "booth.mp4", saiz, mime: "video/mp4" } }), { env: KECIL });
  expect(r.status).toBe(201);
  expect(r.body.upload).toMatchObject({ mod: "multipart", bilBahagian: 3, saizBahagian: 5 * MB });
  const id = r.body.data.id;

  const u = await ali.post(`/api/bahan/${id}/upload/url`, { bahagian: [1, 2, 3] }, { env: KECIL });
  expect(u.body.data).toHaveLength(3);
  expect((await ali.post(`/api/bahan/${id}/upload/url`, { bahagian: [4] }, { env: KECIL })).status).toBe(422);
  const url = (n: number) => u.body.data[n - 1].url as string;
  const potong = (n: number) => bait.subarray((n - 1) * 5 * MB, Math.min(n * 5 * MB, saiz));

  // Sambungan terputus selepas bahagian 1
  expect((await hantar(ali, url(1), potong(1), KECIL)).status).toBe(200);
  const st = await ali.get(`/api/bahan/${id}/upload`, { env: KECIL });
  expect(st.body.selesai).toEqual([{ bahagian: 1, saiz: 5 * MB }]);
  const x = await ali.post(`/api/bahan/${id}/upload/selesai`, {}, { env: KECIL });
  expect(x.status).toBe(409);
  expect(x.body.error).toBe("upload_incomplete");

  // Sambung semula: bahagian 3 & 2
  expect((await hantar(ali, url(3), potong(3), KECIL)).status).toBe(200);
  expect((await hantar(ali, url(2), potong(2), KECIL)).status).toBe(200);
  const s = await ali.post(`/api/bahan/${id}/upload/selesai`, {}, { env: KECIL });
  expect(s.status, JSON.stringify(s.body)).toBe(200);
  expect(s.body.data.status).toBe("menunggu");
  const obj = await env.BAHAN.get(`cpf-pahang/bahan/${id}/asal.mp4`);
  expect(obj!.size).toBe(saiz);
  expect(new Uint8Array(await obj!.arrayBuffer()).subarray(0, 12)).toEqual(bait.subarray(0, 12));
  expect((await db().prepare("SELECT upload_id FROM bahan WHERE id = ?").bind(id).first())!.upload_id).toBeNull();

  // Video distrim dengan Range
  await penyelaras.post(`/api/bahan/${id}/lulus`);
  const rg = await siti.get(`/api/bahan/${id}/fail`, { headers: { range: "bytes=0-99" } });
  expect(rg.status).toBe(206);
  expect(rg.headers.get("content-range")).toBe(`bytes 0-99/${saiz}`);
  expect(rg.bait.length).toBe(100);
  const ekor = await siti.get(`/api/bahan/${id}/fail`, { headers: { range: "bytes=-10" } });
  expect(ekor.headers.get("content-range")).toBe(`bytes ${saiz - 10}-${saiz - 1}/${saiz}`);
});

it("validasi: jenis fail, had saiz, topik wajib, event mesti diluluskan", async () => {
  expect((await ali.post("/api/bahan", payload({ fail: { mime: "application/x-msdownload" } }))).body.errors).toHaveProperty(["fail.mime"]);
  const besar = await ali.post("/api/bahan", payload({ fail: { saiz: 5000 } }), { env: { BAHAN_HAD_GAMBAR_MB: "0.001" } as Partial<Env> });
  expect(besar.status).toBe(422);
  expect(besar.body.errors).toHaveProperty(["fail.saiz"]);
  expect((await ali.post("/api/bahan", { ...payload(), kategoriIds: [] })).body.errors).toHaveProperty("kategoriIds");
  const cadangan = await buatEvent({ nama: "Belum lulus", status: "cadangan", pic_id: aliId, dicipta_oleh: aliId });
  expect((await ali.post("/api/bahan", payload({ eventId: cadangan }))).body.errors).toHaveProperty("eventId");
  expect((await db().prepare("SELECT COUNT(*) n FROM bahan").first<{ n: number }>())!.n).toBe(0);
});

it("fail yang menyamar (kandungan bukan gambar) ditolak dan dibuang", async () => {
  const html = new TextEncoder().encode("<html><script>alert(1)</script></html>");
  const r = await ali.post("/api/bahan", payload({ fail: { saiz: html.length } }));
  const id = r.body.data.id;
  await hantar(ali, (await ali.post(`/api/bahan/${id}/upload/url`)).body.data[0].url, html);
  const s = await ali.post(`/api/bahan/${id}/upload/selesai`);
  expect(s.status).toBe(422);
  expect(s.body.error).toBe("invalid_file");
  expect(await db().prepare("SELECT 1 FROM bahan WHERE id = ?").bind(id).first()).toBeNull();
  expect(await env.BAHAN.head(`cpf-pahang/bahan/${id}/asal.jpg`)).toBeNull();
  expect(await kiraAudit("bahan.fail_ditolak")).toBe(1);
});

it("bahan menunggu/ditolak hanya dilihat pemuat naik dan penyelaras", async () => {
  const id = await upload(ali);
  expect((await ali.get(`/api/bahan/${id}`)).body.data.kebenaran.semak).toBe(false);
  expect((await penyelaras.get(`/api/bahan/${id}`)).body.data.kebenaran.semak).toBe(true);
  // Pegawai terlibat pun tidak nampak sebelum diluluskan
  expect((await siti.get(`/api/bahan/${id}`)).status).toBe(404);
  expect((await siti.get(`/api/bahan/${id}/muat-turun`)).status).toBe(404);
  expect((await siti.get(`/api/bahan/${id}/fail`)).status).toBe(404);
  expect((await siti.get("/api/bahan")).body.total).toBe(0);
  expect((await penyelaras.get("/api/bahan?status=menunggu")).body.total).toBe(1);

  expect((await penyelaras.post(`/api/bahan/${id}/lulus`)).body.data.status).toBe("diluluskan");
  const lihat = await siti.get(`/api/bahan/${id}`);
  expect(lihat.body.data.kebenaran).toMatchObject({ muatTurun: true, edit: false });
  expect((await siti.get("/api/bahan")).body.total).toBe(1);

  const dl = await siti.get(`/api/bahan/${id}/muat-turun`);
  expect(dl.status).toBe(200);
  expect(dl.headers.get("content-disposition")).toContain("attachment;");
  expect(dl.headers.get("content-disposition")).toContain("Poster Kosmetik Selamat.jpg");
  expect(dl.bait.length).toBe(2000);
  expect(dl.headers.get("x-content-type-options")).toBe("nosniff");

  const b = await db().prepare("SELECT bil_muat_turun, bil_paparan FROM bahan WHERE id = ?").bind(id).first();
  expect(b).toEqual({ bil_muat_turun: 1, bil_paparan: 1 });
  expect((await db().prepare("SELECT COUNT(*) n FROM bahan_akses WHERE bahan_id = ?").bind(id).first<{ n: number }>())!.n).toBe(2);
  expect(await kiraAudit("bahan.muat_turun")).toBe(1);
  expect((await new Klien().get(`/api/bahan/${id}/muat-turun`)).status).toBe(401);
});

it("hanya penyelaras boleh lulus/tolak; ditolak → disunting → menunggu semula", async () => {
  const id = await upload(ali);
  expect((await siti.post(`/api/bahan/${id}/lulus`)).status).toBe(404);
  expect((await ali.post(`/api/bahan/${id}/lulus`)).status).toBe(403);
  expect((await penyelaras.post(`/api/bahan/${id}/tolak`)).body.errors).toHaveProperty("sebab");
  const t = await penyelaras.post(`/api/bahan/${id}/tolak`, { sebab: "Wajah orang awam jelas" });
  expect(t.body.data).toMatchObject({ status: "ditolak", sebab: "Wajah orang awam jelas" });
  expect((await penyelaras.post(`/api/bahan/${id}/lulus`)).status).toBe(409);

  const { jenis: _j, fail: _f, ...edit } = payload({ tajuk: "Booth (kabur)", kebenaranGambar: true });
  const e = await ali.put(`/api/bahan/${id}`, edit);
  expect(e.status, JSON.stringify(e.body)).toBe(200);
  expect(e.body.data).toMatchObject({ status: "menunggu", sebab: null, tajuk: "Booth (kabur)", kebenaranGambar: true });
  expect((await ali.put(`/api/bahan/${id}`, { ...edit, jenis: "video" })).status).toBe(422);

  await penyelaras.post(`/api/bahan/${id}/lulus`);
  expect((await ali.put(`/api/bahan/${id}`, edit)).status).toBe(403);
  for (const t of ["bahan.tolak", "bahan.lulus", "bahan.kemaskini"]) expect(await kiraAudit(t)).toBe(1);
});

it("padam: pemuat naik sebelum lulus, penyelaras bila-bila masa", async () => {
  const a = await upload(ali);
  const b = await upload(ali);
  await penyelaras.post(`/api/bahan/${b}/lulus`);
  expect((await ali.req("DELETE", `/api/bahan/${a}`)).status).toBe(200);
  expect((await ali.req("DELETE", `/api/bahan/${b}`)).status).toBe(403);
  expect((await siti.req("DELETE", `/api/bahan/${b}`)).status).toBe(403);
  expect((await penyelaras.req("DELETE", `/api/bahan/${b}`)).status).toBe(200);
  const n = await db().prepare("SELECT COUNT(*) semua, COUNT(deleted_at) dipadam FROM bahan").first();
  expect(n).toEqual({ semua: 2, dipadam: 2 });
  expect((await penyelaras.get(`/api/bahan/${b}`)).status).toBe(404);
});

it("draf hanya boleh diurus pemiliknya; batal upload membuang semuanya", async () => {
  const r = await ali.post("/api/bahan", payload({ jenis: "video", fail: { nama: "v.mp4", saiz: 11 * MB, mime: "video/mp4" } }), { env: KECIL });
  const id = r.body.data.id;
  expect((await siti.get(`/api/bahan/${id}/upload`)).status).toBe(404);
  expect((await siti.post(`/api/bahan/${id}/upload/url`, { bahagian: [1] })).status).toBe(404);
  expect((await hantar(siti, `/api/bahan/${id}/upload/bahagian?partNumber=1`, mp4(5 * MB), KECIL)).status).toBe(404);
  // Draf tidak muncul dalam galeri, walaupun untuk pemiliknya
  expect((await ali.get("/api/bahan")).body.total).toBe(0);
  expect((await ali.req("DELETE", `/api/bahan/${id}/upload`)).status).toBe(200);
  expect(await db().prepare("SELECT 1 FROM bahan WHERE id = ?").bind(id).first()).toBeNull();
});

it("penapis galeri: jenis, topik, event, carian, tarikh, pegawai", async () => {
  const event = await buatEvent({ nama: "Pameran Hari Farmasi", pic_id: aliId, dicipta_oleh: aliId });
  const am = await idRujukan("kategori_bahan", "Am");
  const a = await upload(ali, { eventId: event, tajuk: "Gambar booth" });
  const b = await upload(ali, {
    tajuk: "Video iklan", jenis: "video", tarikh: "2026-11-01", kategoriIds: [am], fail: { nama: "x.mp4", mime: "video/mp4" },
  }, mp4(500));
  for (const id of [a, b]) await penyelaras.post(`/api/bahan/${id}/lulus`);
  const ids = async (qs: string) => (await siti.get(`/api/bahan?${qs}`)).body.data.map((x: { id: string }) => x.id);
  expect(await ids("jenis=video")).toEqual([b]);
  expect(await ids(`kategoriId=${am}`)).toEqual([b]);
  expect(await ids(`eventId=${event}`)).toEqual([a]);
  expect(await ids("q=hari+farmasi")).toEqual([a]);
  expect(await ids("dari=2026-11-15")).toEqual([a]);
  expect(await ids(`pegawaiId=${sitiId}`)).toHaveLength(2);
  expect((await siti.get("/api/bahan?jenis=exe")).status).toBe(422);
});

it("ZIP ikut event: senarai bahan diluluskan sahaja (dibina dalam pelayar)", async () => {
  const event = await buatEvent({ nama: "Ceramah Kosmetik", status: "selesai", pic_id: aliId, dicipta_oleh: aliId });
  expect((await siti.get(`/api/events/${event}/bahan-zip`)).status).toBe(404);
  const a = await upload(ali, { eventId: event, tajuk: "Booth" });
  const b = await upload(ali, { eventId: event, tajuk: "Booth" });
  await upload(ali, { eventId: event, tajuk: "Belum lulus" });
  for (const id of [a, b]) await penyelaras.post(`/api/bahan/${id}/lulus`);

  const r = await siti.get(`/api/events/${event}/bahan-zip`);
  expect(r.status).toBe(200);
  expect(r.body.data.nama).toBe("ceramah-kosmetik-bahan.zip");
  expect(r.body.data.fail.map((f: { nama: string }) => f.nama)).toEqual(["Booth.jpg", "Booth (2).jpg"]);
  for (const f of r.body.data.fail) expect((await siti.get(f.url)).status).toBe(200);
  expect(await kiraAudit("bahan.zip")).toBe(1);
});

it("draf lama dibuang oleh penjadual", async () => {
  tetapMasa("2026-12-01T00:00:00Z");
  const lama = (await ali.post("/api/bahan", payload({ jenis: "video", fail: { nama: "v.mp4", saiz: 11 * MB, mime: "video/mp4" } }), { env: KECIL })).body.data.id;
  tetapMasa("2026-12-04T12:00:00Z");
  const baru = (await ali.post("/api/bahan", payload())).body.data.id;
  expect(await bersihDraf(env, Date.parse("2026-12-04T12:00:00Z"))).toBe(1);
  const ada = (await db().prepare("SELECT id FROM bahan").all<{ id: string }>()).results.map((x) => x.id);
  expect(ada).toEqual([baru]);
  expect(ada).not.toContain(lama);
});

it("tetapan upload: had saiz & jenis fail", async () => {
  const r = await ali.get("/api/bahan/tetapan");
  expect(r.body.data.video.hadSaiz).toBe(2048 * MB);
  expect(r.body.data.gambar.mime["image/jpeg"]).toBe("jpg");
});

it("kuota storan: muat naik ditolak bila jumlah (fail + draf) melebihi had", async () => {
  const had = { STORAN_KUOTA_GB: String(10_000 / 1024 ** 3) } as Partial<Env>; // 10,000 bait
  await upload(ali, {}, jpeg(4000), false); // 4000 dalam bucket

  const r = await ali.post("/api/bahan", payload({ fail: { saiz: 7000 } }), { env: had });
  expect(r.status).toBe(422);
  expect(r.body.errors["fail.saiz"][0]).toContain("Storan platform hampir penuh");
  // 3000 muat; draf yang sedang dimuat naik dikira sebagai tempahan
  expect((await ali.post("/api/bahan", payload({ fail: { saiz: 3000 } }), { env: had })).status).toBe(201);
  expect((await ali.post("/api/bahan", payload({ fail: { saiz: 3500 } }), { env: had })).status).toBe(422);

  expect((await ali.get("/api/storan", { env: had })).status).toBe(403);
  const s = await penyelaras.get("/api/storan", { env: had });
  expect(s.body.data).toEqual({ guna: 4000, tempahan: 3000, had: 10_000, peratus: 70 });
  // Tiada had (lalai)
  expect((await ali.post("/api/bahan", payload({ fail: { saiz: 9000 } }))).status).toBe(201);
});
