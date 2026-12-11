import { beforeEach, expect, it } from "vitest";
import { Klien, buatPengguna, db, idRujukan, kiraAudit } from "./bantu";

let penyelaras: Klien, ali: Klien, siti: Klien, lain: Klien;
let aliId: string, sitiId: string, lainId: string;
let payload: (o?: Record<string, unknown>) => Record<string, unknown>;

beforeEach(async () => {
  await buatPengguna({ email: "penyelaras@moh.gov.my", name: "Penyelaras", roles: ["penyelaras", "pegawai"] });
  aliId = (await buatPengguna({ email: "ali@moh.gov.my", name: "Ali", roles: ["pegawai"] })).id;
  sitiId = (await buatPengguna({ email: "siti@moh.gov.my", name: "Siti", roles: ["pegawai"] })).id;
  lainId = (await buatPengguna({ email: "lain@moh.gov.my", name: "Lain", roles: ["pegawai"] })).id;
  [penyelaras, ali, siti, lain] = (await Promise.all(
    ["penyelaras", "ali", "siti", "lain"].map((n) => new Klien().sebagai(`${n}@moh.gov.my`)),
  )) as [Klien, Klien, Klien, Klien];
  const jenis = await idRujukan("jenis_event", "Pameran");
  const kuantan = await idRujukan("daerah", "Kuantan");
  payload = (o = {}) => ({
    nama: "Pameran Kenali Ubat Anda", jenisEventId: jenis,
    mula: "2027-01-15T09:00:00+08:00", tamat: "2027-01-15T13:00:00+08:00",
    daerahId: kuantan, tempat: "East Coast Mall", penganjur: "CPF Pahang", sasaranPeserta: 200,
    picId: aliId, pegawaiIds: [sitiId], ...o,
  });
});

async function cadang(k: Klien, o: Record<string, unknown> = {}) {
  const r = await k.post("/api/events", payload(o));
  expect(r.status, JSON.stringify(r.body)).toBe(201);
  return r.body.data.id as string;
}

it("pegawai mencadang event; masa disimpan tepat (zon waktu)", async () => {
  const r = await ali.post("/api/events", payload());
  expect(r.status).toBe(201);
  expect(r.body.data).toMatchObject({
    status: "cadangan", pic: { id: aliId }, jenisEvent: { nama: "Pameran" }, daerah: { nama: "Kuantan" },
    kebenaran: { edit: true, semak: false },
  });
  expect(r.body.data.pegawai).toHaveLength(1);
  expect(r.body.data.mula).toBe("2027-01-15T01:00:00+00:00");
  expect(await kiraAudit("event.cipta")).toBe(1);
});

it("validasi borang", async () => {
  const r = await ali.post("/api/events", payload({ tamat: "2027-01-15T08:00:00+08:00", tempat: null, picId: null }));
  expect(r.status).toBe(422);
  expect(Object.keys(r.body.errors)).toEqual(expect.arrayContaining(["tamat", "tempat", "picId"]));
  const menunggu = await buatPengguna({ status: "menunggu" });
  const r2 = await ali.post("/api/events", payload({ picId: menunggu.id }));
  expect(r2.status).toBe(422);
  expect(r2.body.errors.picId).toEqual(["PIC mesti pegawai aktif."]);
});

it("cadangan hanya dilihat pencipta, PIC, pegawai terlibat dan penyelaras", async () => {
  const id = await cadang(ali);
  for (const k of [ali, siti, penyelaras]) expect((await k.get(`/api/events/${id}`)).status).toBe(200);
  expect((await lain.get(`/api/events/${id}`)).status).toBe(404);
  expect((await lain.get("/api/events")).body.data).toHaveLength(0);
  const l = await penyelaras.post(`/api/events/${id}/lulus`);
  expect(l.body.data.status).toBe("diluluskan");
  expect((await lain.get(`/api/events/${id}`)).status).toBe(200);
  expect((await lain.get("/api/events")).body.data).toHaveLength(1);
});

it("hanya penyelaras boleh lulus / tolak", async () => {
  const id = await cadang(ali);
  expect((await ali.post(`/api/events/${id}/lulus`)).status).toBe(403);
  expect((await penyelaras.post(`/api/events/${id}/tolak`)).status).toBe(422);
  const r = await penyelaras.post(`/api/events/${id}/tolak`, { sebab: "Tarikh bertembung dengan cuti" });
  expect(r.status).toBe(200);
  expect(r.body.data).toMatchObject({ status: "ditolak", sebab: "Tarikh bertembung dengan cuti" });
  expect((await penyelaras.post(`/api/events/${id}/lulus`)).status).toBe(409);
  expect(await kiraAudit("event.tolak")).toBe(1);
});

it("event ditolak disunting pencipta → dihantar semula sebagai cadangan", async () => {
  const id = await cadang(ali);
  await penyelaras.post(`/api/events/${id}/tolak`, { sebab: "Tukar tarikh" });
  const r = await ali.put(`/api/events/${id}`, payload({ mula: "2027-01-16T09:00:00+08:00", tamat: "2027-01-16T12:00:00+08:00" }));
  expect(r.status).toBe(200);
  expect(r.body.data).toMatchObject({ status: "cadangan", sebab: null });
  expect((await siti.put(`/api/events/${id}`, payload())).status).toBe(403);
});

it("selepas diluluskan, hanya penyelaras boleh sunting", async () => {
  const id = await cadang(ali);
  await penyelaras.post(`/api/events/${id}/lulus`);
  expect((await ali.put(`/api/events/${id}`, payload())).status).toBe(403);
  const r = await penyelaras.put(`/api/events/${id}`, payload({ nama: "Nama baharu" }));
  expect(r.status).toBe(200);
  expect(r.body.data).toMatchObject({ status: "diluluskan", nama: "Nama baharu" });
});

it("amaran pertindihan jadual pegawai", async () => {
  const a = await cadang(ali);
  const r = await siti.post("/api/events", payload({
    nama: "Ceramah", mula: "2027-01-15T12:00:00+08:00", tamat: "2027-01-15T15:00:00+08:00", picId: sitiId, pegawaiIds: [],
  }));
  expect(r.status).toBe(201);
  expect(r.body.pertindihan).toHaveLength(1);
  expect(r.body.pertindihan[0].event.id).toBe(a);
  expect(r.body.pertindihan[0].pegawai.id).toBe(sitiId);
  const s = await ali.post("/api/events/semak-pertindihan", {
    mula: "2027-01-15T13:00:00+08:00", tamat: "2027-01-15T14:00:00+08:00", picId: aliId, pegawaiIds: [],
  });
  expect(s.status).toBe(200);
  expect(s.body.data).toHaveLength(0);
  expect((await ali.post(`/api/events/${a}/batal`, { sebab: "Penganjur tarik diri" })).status).toBe(200);
  const s2 = await ali.post("/api/events/semak-pertindihan", { mula: "2027-01-15T10:00:00+08:00", tamat: "2027-01-15T11:00:00+08:00", picId: aliId });
  expect(s2.body.data).toHaveLength(0);
});

it("laporan selepas event → selesai", async () => {
  const id = await cadang(ali, {
    mula: new Date(Date.now() - 2 * 86400000).toISOString(), tamat: new Date(Date.now() - 86400000).toISOString(),
  });
  const lapor = { pesertaSebenar: 180, ringkasan: "Sambutan baik.", isu: null };
  expect((await ali.post(`/api/events/${id}/laporan`, lapor)).status).toBe(403);
  const l = await penyelaras.post(`/api/events/${id}/lulus`);
  expect(l.body.data.kebenaran.laporan).toBe(true);
  expect((await siti.post(`/api/events/${id}/laporan`, lapor)).status).toBe(403);
  expect((await ali.post(`/api/events/${id}/laporan`, { ringkasan: "" })).status).toBe(422);
  const r = await ali.post(`/api/events/${id}/laporan`, lapor);
  expect(r.status).toBe(200);
  expect(r.body.data).toMatchObject({ status: "selesai", laporan: { pesertaSebenar: 180, dihantarOleh: { id: aliId } } });
  expect((await ali.post(`/api/events/${id}/laporan`, lapor)).status).toBe(403);
});

it("laporan ditolak sebelum event tamat", async () => {
  const id = await cadang(ali);
  await penyelaras.post(`/api/events/${id}/lulus`);
  const r = await ali.post(`/api/events/${id}/laporan`, { pesertaSebenar: 1, ringkasan: "x" });
  expect(r.status).toBe(403);
  expect(r.body.message).toBe("Laporan hanya boleh dihantar selepas event tamat.");
});

it("pembatalan: pencipta untuk cadangan, penyelaras untuk diluluskan", async () => {
  const id = await cadang(ali);
  await penyelaras.post(`/api/events/${id}/lulus`);
  expect((await ali.post(`/api/events/${id}/batal`, { sebab: "x" })).status).toBe(403);
  expect((await penyelaras.post(`/api/events/${id}/batal`)).status).toBe(422);
  const r = await penyelaras.post(`/api/events/${id}/batal`, { sebab: "Hujan lebat" });
  expect(r.body.data.status).toBe("dibatalkan");
});

it("tapis julat tarikh dan event saya", async () => {
  await cadang(ali);
  await cadang(lain, { nama: "Februari", mula: "2027-02-10T09:00:00+08:00", tamat: "2027-02-10T12:00:00+08:00", picId: lainId, pegawaiIds: [] });
  const nama = (r: { body: { data: { nama: string }[] } }) => r.body.data.map((e) => e.nama);
  expect(nama(await penyelaras.get("/api/events?dari=2027-02-01T00:00:00%2B08:00&hingga=2027-03-01T00:00:00%2B08:00"))).toEqual(["Februari"]);
  expect(nama(await siti.get("/api/events?saya=1"))).toEqual(["Pameran Kenali Ubat Anda"]);
  expect(nama(await penyelaras.get("/api/events?status=cadangan"))).toHaveLength(2);
});

it("direktori pegawai hanya pengguna aktif", async () => {
  await buatPengguna({ name: "Baharu", status: "menunggu" });
  const nama = (await ali.get("/api/pegawai")).body.data.map((u: { name: string }) => u.name);
  expect(nama).toEqual(expect.arrayContaining(["Ali", "Siti"]));
  expect(nama).not.toContain("Baharu");
});

it("tanpa sesi → 401", async () => {
  expect((await new Klien().get("/api/events")).status).toBe(401);
  expect((await db().prepare("SELECT COUNT(*) n FROM events").first<{ n: number }>())!.n).toBe(0);
});
