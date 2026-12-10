import { beforeEach, expect, it } from "vitest";
import { Klien, buatPengguna, kiraAudit } from "./bantu";

let superK: Klien;
let pegawaiK: Klien;

beforeEach(async () => {
  await buatPengguna({ email: "super@moh.gov.my", roles: ["superadmin"] });
  await buatPengguna({ email: "pegawai@moh.gov.my", roles: ["pegawai"] });
  superK = await new Klien().sebagai("super@moh.gov.my");
  pegawaiK = await new Klien().sebagai("pegawai@moh.gov.my");
});

const nama = (r: { body: { data: { nama: string }[] } }) => r.body.data.map((x) => x.nama);

it("seed ada 11 daerah Pahang", async () => {
  const r = await pegawaiK.get("/api/ref/daerah");
  expect(r.body.data).toHaveLength(11);
  expect(nama(r)).toContain("Kuantan");
  expect(nama(r)[0]).toBe("Bentong");
});

it("jenis tidak sah → 404", async () => {
  expect((await pegawaiK.get("/api/ref/entah")).status).toBe(404);
});

it("pegawai boleh baca tetapi tidak boleh cipta/ubah", async () => {
  expect((await pegawaiK.post("/api/ref/jenis-event", { nama: "Webinar" })).status).toBe(403);
  expect((await pegawaiK.patch("/api/ref/jenis-event/1", { nama: "X" })).status).toBe(403);
});

it("superadmin cipta; nama pendua ditolak; nyahaktif disembunyikan", async () => {
  const c = await superK.post("/api/ref/jenis-event", { nama: "Webinar" });
  expect(c.status).toBe(201);
  expect((await superK.post("/api/ref/jenis-event", { nama: "webinar" })).status).toBe(409);
  expect((await superK.patch(`/api/ref/jenis-event/${c.body.data.id}`, { aktif: false })).status).toBe(200);
  expect(nama(await pegawaiK.get("/api/ref/jenis-event"))).not.toContain("Webinar");
  expect(nama(await superK.get("/api/ref/jenis-event?semua=1"))).toContain("Webinar");
  expect(nama(await pegawaiK.get("/api/ref/jenis-event?semua=1"))).not.toContain("Webinar");
  expect((await kiraAudit("rujukan.cipta")) + (await kiraAudit("rujukan.kemaskini"))).toBe(2);
});

it("lokasi boleh dipaut ke daerah", async () => {
  const kuantan = (await superK.get("/api/ref/daerah")).body.data.find((d: { nama: string }) => d.nama === "Kuantan");
  const r = await superK.post("/api/ref/lokasi", { nama: "Dewan Jubli Perak", daerahId: kuantan.id, alamat: "Kuantan, Pahang" });
  expect(r.status).toBe(201);
  expect(r.body.data).toMatchObject({ daerahId: kuantan.id, alamat: "Kuantan, Pahang", aktif: true });
  expect((await superK.post("/api/ref/lokasi", { nama: "X", daerahId: 9999 })).status).toBe(422);
});

it("nama kosong ditolak", async () => {
  const r = await superK.post("/api/ref/daerah", { nama: "  " });
  expect(r.status).toBe(422);
  expect(r.body.errors.nama[0]).toBe("Nama diperlukan.");
});

it("item tidak wujud → 404", async () => {
  expect((await superK.patch("/api/ref/daerah/99999", { nama: "X" })).status).toBe(404);
});
