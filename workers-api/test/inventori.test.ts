import { env } from "cloudflare:workers";
import { beforeEach, expect, it } from "vitest";
import { gunaStoran } from "../src/lib/storan";
import { Klien, buatPengguna, idRujukan, kiraAudit } from "./bantu";

let stor: Klien, ali: Klien;
let kat: number;
let cipta: (o?: Record<string, unknown>) => Promise<{ status: number; body: any }>;

const JPEG = (n = 2000) => new Uint8Array([0xff, 0xd8, 0xff, 0xe0, ...new Array(n).fill(7)]);
const PNG = () => new Uint8Array([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, ...new Array(500).fill(1)]);

beforeEach(async () => {
  await buatPengguna({ email: "stor@moh.gov.my", name: "Pengurus Stor", roles: ["pengurus_stor", "pegawai"] });
  await buatPengguna({ email: "ali@moh.gov.my", name: "Ali", roles: ["pegawai"] });
  [stor, ali] = (await Promise.all(["stor", "ali"].map((n) => new Klien().sebagai(`${n}@moh.gov.my`)))) as [Klien, Klien];
  kat = await idRujukan("kategori_inventori", "Khemah");
  cipta = (o = {}) => stor.post("/api/inventori", {
    nama: "Khemah 10x10", kategoriId: kat, jenis: "berunit", kuantiti: 3, lokasiSimpanan: "Stor A, rak 2", ...o,
  });
});

it("pengurus stor daftar item berunit: kod auto, unit dengan kod sendiri, sejarah & audit", async () => {
  const r = await cipta();
  expect(r.status, JSON.stringify(r.body)).toBe(201);
  expect(r.body.data).toMatchObject({ kod: "INV-0001", ringkasan: { jumlah: 3, tersedia: 3 }, kebenaran: { urus: true } });
  expect(r.body.data.units.map((u: any) => u.kod)).toEqual(["INV-0001-01", "INV-0001-02", "INV-0001-03"]);
  expect(r.body.data.units[0].id).toMatch(/^[0-9a-z]{26}$/);

  const p = await cipta({ nama: "Risalah ubat", jenis: "pukal", kuantiti: 500 });
  expect(p.status).toBe(201);
  expect(p.body.data).toMatchObject({ kod: "INV-0002", units: [], ringkasan: { tersedia: 500 } });

  const id = r.body.data.id;
  const t = await stor.post(`/api/inventori/${id}/unit`, { bilangan: 2 });
  expect(t.status).toBe(200);
  expect(t.body.data.units[4].kod).toBe("INV-0001-05");

  const s = await ali.get(`/api/inventori/${id}/sejarah`);
  expect(s.status).toBe(200);
  expect(s.body.data.map((g: any) => g.jenis)).toEqual(["unit_tambah", "daftar"]);
  expect(s.body.data[1]).toMatchObject({ kuantiti: 3, oleh: { name: "Pengurus Stor" } });
  expect(await kiraAudit("inventori.cipta")).toBe(2);
  const a = await env.DB.prepare("SELECT data FROM audit_logs WHERE tindakan = 'inventori.cipta' ORDER BY id LIMIT 1").first<{ data: string }>();
  expect(JSON.parse(a!.data)).toEqual({ kod: "INV-0001", nama: "Khemah 10x10" });
});

it("kod unit bersambung melepasi 99 dan kod item tidak berulang selepas dipadam", async () => {
  const id = (await cipta({ kuantiti: 200 })).body.data.id;
  const r = await stor.post(`/api/inventori/${id}/unit`, { bilangan: 2 });
  expect(r.body.data.units.slice(-3).map((u: any) => u.kod)).toEqual(["INV-0001-200", "INV-0001-201", "INV-0001-202"]);
  expect((await stor.req("DELETE", `/api/inventori/${id}`)).status).toBe(200);
  expect((await cipta()).body.data.kod).toBe("INV-0002");
  expect((await ali.get(`/api/inventori/${id}`)).status).toBe(404);
});

it("pegawai biasa boleh lihat tetapi tidak boleh urus", async () => {
  const id = (await cipta()).body.data.id;
  const l = await ali.get("/api/inventori");
  expect(l.body).toMatchObject({ total: 1, pageSize: 24, page: 1 });
  expect((await ali.get(`/api/inventori/${id}`)).body.data.kebenaran.urus).toBe(false);
  expect((await ali.post("/api/inventori", {})).status).toBe(403);
  expect((await ali.put(`/api/inventori/${id}`, { nama: "X" })).status).toBe(403);
  expect((await ali.post(`/api/inventori/${id}/unit`, { bilangan: 1 })).status).toBe(403);
});

it("pengesahan borang item", async () => {
  const r = await stor.post("/api/inventori", { kuantiti: -1, nilai: "abc" });
  expect(r.status).toBe(422);
  expect(r.body.errors).toMatchObject({
    nama: ["Nama item diperlukan."], kategoriId: ["Pilih kategori."], jenis: ["Pilih jenis item."],
    kuantiti: ["Kuantiti tidak boleh negatif."], nilai: ["Nilai mesti nombor."],
  });
  expect((await cipta({ kategoriId: 9999 })).body.errors.kategoriId).toEqual(["Kategori tidak sah."]);
  expect((await cipta({ kuantiti: 201 })).body.errors.kuantiti).toEqual(["Maksimum 200 unit sekali daftar."]);

  const ok = await cipta({ nilai: "150" });
  expect(ok.body.data.nilai).toBe("150.00");
  const u = await stor.put(`/api/inventori/${ok.body.data.id}`, { nama: "Khemah besar", nilai: null });
  expect(u.status).toBe(200);
  expect(u.body.data).toMatchObject({ nama: "Khemah besar", nilai: null, lokasiSimpanan: "Stor A, rak 2" });
  const a = await env.DB.prepare("SELECT data FROM audit_logs WHERE tindakan = 'inventori.kemaskini'").first<{ data: string }>();
  expect(JSON.parse(a!.data)).toEqual({ dari: { nama: "Khemah 10x10", nilai: "150.00" }, ke: { nama: "Khemah besar", nilai: null } });
  // Tiada perubahan → tiada audit
  await stor.put(`/api/inventori/${ok.body.data.id}`, { nama: "Khemah besar" });
  expect(await kiraAudit("inventori.kemaskini")).toBe(1);
});

it("status unit: penyelenggaraan/hilang direkod; dipinjam tidak boleh ditetapkan manual", async () => {
  const item = (await cipta()).body.data;
  const unit = item.units[0].id;
  const r = await stor.patch(`/api/inventori/unit/${unit}`, { status: "penyelenggaraan", catatan: "Tiang patah" });
  expect(r.status).toBe(200);
  expect(r.body.data).toMatchObject({ status: "penyelenggaraan", catatan: "Tiang patah" });
  expect((await stor.patch(`/api/inventori/unit/${unit}`, { status: "dipinjam" })).status).toBe(422);

  const d = await stor.get(`/api/inventori/${item.id}`);
  expect(d.body.data.ringkasan).toMatchObject({ tersedia: 2, penyelenggaraan: 1 });
  const s = await stor.get(`/api/inventori/${item.id}/sejarah`);
  expect(s.body.data[0]).toMatchObject({ jenis: "status", ke: "penyelenggaraan", catatan: "Tiang patah", unit: { kod: "INV-0001-01" } });

  // Unit yang sedang dipinjam tak boleh diubah manual; item tak boleh dipadam
  await env.DB.prepare("UPDATE inventori_unit SET status = 'dipinjam' WHERE id = ?").bind(item.units[1].id).run();
  expect((await stor.patch(`/api/inventori/unit/${item.units[1].id}`, { status: "hilang" })).status).toBe(409);
  expect((await stor.req("DELETE", `/api/inventori/${item.id}`)).status).toBe(409);
});

it("pelarasan stok pukal: tak boleh jadi negatif, sebab wajib", async () => {
  const id = (await cipta({ jenis: "pukal", kuantiti: 100 })).body.data.id;
  const a = await stor.post(`/api/inventori/${id}/stok`, { perubahan: -30 });
  expect(a.status).toBe(422);
  expect(a.body.errors.catatan).toEqual(["Nyatakan sebab pelarasan."]);
  const b = await stor.post(`/api/inventori/${id}/stok`, { perubahan: -30, catatan: "Diedar di sekolah" });
  expect(b.status).toBe(200);
  expect(b.body.data.kuantiti).toBe(70);
  const c = await stor.post(`/api/inventori/${id}/stok`, { perubahan: -71, catatan: "x" });
  expect(c.status).toBe(422);
  expect(c.body.message).toBe("Stok tidak mencukupi (ada 70).");
  expect((await stor.post(`/api/inventori/${id}/stok`, { perubahan: 0, catatan: "x" })).body.errors.perubahan).toEqual(["Perubahan tidak boleh 0."]);
  const s = await stor.get(`/api/inventori/${id}/sejarah`);
  expect(s.body.data[0]).toMatchObject({ jenis: "stok", kuantiti: -30, dari: "100", ke: "70" });
});

it("carian & penapis, termasuk kod unit", async () => {
  await cipta();
  await cipta({ nama: "TV 55 inci", kuantiti: 1, kategoriId: await idRujukan("kategori_inventori", "Elektronik (TV/Skrin)") });
  await cipta({ nama: "Risalah", jenis: "pukal", kuantiti: 0, kategoriId: await idRujukan("kategori_inventori", "Risalah & Cetakan") });
  const nama = async (q: string) => (await ali.get(`/api/inventori?${q}`)).body.data.map((i: any) => i.nama);
  expect(await nama("q=tv")).toEqual(["TV 55 inci"]);
  expect(await nama("q=INV-0001-02")).toEqual(["Khemah 10x10"]);
  expect(await nama("jenis=pukal")).toEqual(["Risalah"]);
  expect(await nama("status=tersedia")).toEqual(["Khemah 10x10", "TV 55 inci"]);
  expect(await nama(`kategoriId=${kat}`)).toEqual(["Khemah 10x10"]);
  expect(await nama("q=100%25")).toEqual([]);
  expect((await ali.get("/api/inventori?status=entah")).status).toBe(422);
});

it("imbas kod: unit atau item", async () => {
  const item = (await cipta()).body.data;
  const u = await ali.get("/api/inventori/kod/inv-0001-02");
  expect(u.status).toBe(200);
  expect(u.body.data).toEqual({ itemId: item.id, unitId: item.units[1].id, kod: "INV-0001-02" });
  expect((await ali.get("/api/inventori/kod/INV-0001")).body.data.unitId).toBeNull();
  const x = await ali.get("/api/inventori/kod/INV-9999");
  expect(x.status).toBe(404);
  expect(x.body.message).toBe("Kod INV-9999 tidak dijumpai.");
});

it("gambar item: disimpan dalam R2 (gambar + thumbnail), dihidang melalui Worker; bukan gambar ditolak", async () => {
  const id = (await cipta()).body.data.id;
  const borang = new FormData();
  borang.append("gambar", new File([JPEG(3000)], "khemah.jpg", { type: "image/jpeg" }));
  borang.append("thumbnail", new File([PNG()], "t.png", { type: "image/png" }));
  const r = await stor.req("POST", `/api/inventori/${id}/gambar`, { body: borang });
  expect(r.status, JSON.stringify(r.body)).toBe(200);
  expect(r.body.data.gambarUrl).toMatch(new RegExp(`^/api/inventori/${id}/gambar\\?v=`));
  expect(r.body.data.thumbnailUrl).toMatch(new RegExp(`^/api/inventori/${id}/thumbnail\\?v=`));
  const row = await env.DB.prepare("SELECT gambar_key, thumbnail_key, gambar_saiz FROM inventori_item WHERE id = ?").bind(id)
    .first<{ gambar_key: string; thumbnail_key: string; gambar_saiz: number }>();
  expect(row!.gambar_saiz).toBe(3004 + 508);
  expect(await env.BAHAN.head(row!.gambar_key)).not.toBeNull();

  const g = await ali.get(r.body.data.gambarUrl);
  expect(g.status).toBe(200);
  expect(g.headers.get("content-type")).toBe("image/jpeg");
  expect(g.bait.length).toBe(3004);
  const t = await ali.get(r.body.data.thumbnailUrl);
  expect(t.headers.get("content-type")).toBe("image/png");
  // Senarai juga memaparkan thumbnail
  expect((await ali.get("/api/inventori")).body.data[0].thumbnailUrl).toBe(r.body.data.thumbnailUrl);
  // Kuota storan mengira gambar inventori
  expect((await gunaStoran(env.DB)).guna).toBe(3004 + 508);

  const palsu = new FormData();
  palsu.append("gambar", new File(["<html>bukan gambar</html>"], "palsu.jpg", { type: "image/jpeg" }));
  const p = await stor.req("POST", `/api/inventori/${id}/gambar`, { body: palsu });
  expect(p.status).toBe(422);
  expect(p.body.errors.gambar).toEqual(["Format gambar tidak disokong (JPG, PNG atau WEBP sahaja)."]);

  // Ganti gambar → objek lama dibuang
  const ganti = new FormData();
  ganti.append("gambar", new File([JPEG(100)], "b.jpg", { type: "image/jpeg" }));
  const r2 = await stor.req("POST", `/api/inventori/${id}/gambar`, { body: ganti });
  expect(r2.body.data.thumbnailUrl).not.toBe(r.body.data.thumbnailUrl);
  expect(await env.BAHAN.head(row!.gambar_key)).toBeNull();
  expect(await env.BAHAN.head(row!.thumbnail_key)).toBeNull();

  const del = await stor.req("DELETE", `/api/inventori/${id}/gambar`);
  expect(del.body.data).toMatchObject({ gambarUrl: null, thumbnailUrl: null });
  expect((await ali.get(r2.body.data.gambarUrl)).status).toBe(404);
});

it("gambar ditolak apabila kuota storan penuh", async () => {
  const id = (await cipta()).body.data.id;
  const borang = new FormData();
  borang.append("gambar", new File([JPEG(3000)], "k.jpg", { type: "image/jpeg" }));
  const r = await stor.req("POST", `/api/inventori/${id}/gambar`, { body: borang, env: { STORAN_KUOTA_GB: "0.000001" } });
  expect(r.status).toBe(422);
  expect(r.body.errors.gambar[0]).toContain("Storan platform hampir penuh");
});

it("import: semak dahulu, semua-atau-tiada, kategori baharu pilihan", async () => {
  const baris = [
    { nama: "Banner Ubat Palsu", kategori: "banner / bunting", jenis: "Berunit", kuantiti: "2", lokasiSimpanan: "Stor B", nilai: "RM 1,200.50" },
    { nama: "Beg kertas", kategori: "Cenderahati", jenis: "pukal", kuantiti: "300" },
    { nama: "", kategori: "Khemah", jenis: "apa", kuantiti: "dua" },
  ];
  const s = await stor.post("/api/inventori/import", { baris, simpan: false });
  expect(s.status).toBe(200);
  expect(s.body.data.ralat).toHaveLength(2);
  expect(s.body.data.ralat[0]).toMatchObject({ baris: 3 });
  expect(s.body.data.ralat[1].mesej).toContain("Nama kosong");
  expect(s.body.data.ralat[1].mesej).toContain("Jenis mesti");
  expect(s.body.data.ralat[1].mesej).toContain("Kuantiti mesti");
  expect(s.body.data.kategoriSah).toContain("Khemah");

  // Simpan dengan ralat → 422, tiada apa disimpan
  expect((await stor.post("/api/inventori/import", { baris, simpan: true })).status).toBe(422);
  expect((await env.DB.prepare("SELECT count(*) n FROM inventori_item").first<{ n: number }>())!.n).toBe(0);

  // Buang baris rosak, benarkan kategori baharu
  const ok = baris.slice(0, 2);
  const c = await stor.post("/api/inventori/import", { baris: ok, simpan: false, kategoriBaharu: true });
  expect(c.body.data).toMatchObject({ ralat: [], kategoriBaharu: ["Cenderahati"], unit: 2 });
  const d = await stor.post("/api/inventori/import", { baris: ok, simpan: true, kategoriBaharu: true });
  expect(d.status).toBe(201);
  expect(d.body.data.dicipta).toBe(2);

  const banner = await env.DB.prepare("SELECT * FROM inventori_item WHERE nama = 'Banner Ubat Palsu'").first<any>();
  expect(banner).toMatchObject({ kod: "INV-0001", nilai: "1200.50", lokasi_simpanan: "Stor B" });
  expect((await env.DB.prepare("SELECT count(*) n FROM inventori_unit WHERE item_id = ?").bind(banner.id).first<{ n: number }>())!.n).toBe(2);
  const beg = await env.DB.prepare("SELECT i.kod, i.kuantiti, k.nama AS k FROM inventori_item i JOIN kategori_inventori k ON k.id = i.kategori_inventori_id WHERE i.nama = 'Beg kertas'").first<any>();
  expect(beg).toEqual({ kod: "INV-0002", kuantiti: 300, k: "Cenderahati" });
  const sej = await stor.get(`/api/inventori/${banner.id}/sejarah`);
  expect(sej.body.data[0]).toMatchObject({ jenis: "import", kuantiti: 2 });
  expect(await kiraAudit("inventori.import")).toBe(1);
});

it("import besar: 1000 baris dalam satu permintaan; had jumlah unit", async () => {
  const baris = Array.from({ length: 1000 }, (_, i) => ({ nama: `Item ${i + 1}`, kategori: "Khemah", jenis: i % 2 ? "pukal" : "u", kuantiti: "2" }));
  const r = await stor.post("/api/inventori/import", { baris, simpan: true });
  expect(r.status, JSON.stringify(r.body).slice(0, 300)).toBe(201);
  const n = await env.DB.prepare("SELECT (SELECT count(*) FROM inventori_item) i, (SELECT count(*) FROM inventori_unit) u, (SELECT max(kod) FROM inventori_item) k").first<any>();
  expect(n).toEqual({ i: 1000, u: 1000, k: "INV-1000" });

  const besar = Array.from({ length: 11 }, (_, i) => ({ nama: `Rak ${i}`, kategori: "Khemah", jenis: "berunit", kuantiti: "200" }));
  const b = await stor.post("/api/inventori/import", { baris: besar, simpan: true });
  expect(b.status).toBe(422);
  expect(b.body.data.ralat[0].mesej).toContain("melebihi had 2000");
  expect((await stor.post("/api/inventori/import", { baris: [], simpan: true })).body.errors.baris).toEqual(["Tiada baris untuk diimport."]);
});

it("label QR: satu setiap unit aktif, satu untuk item pukal", async () => {
  const a = (await cipta()).body.data;
  const b = (await cipta({ nama: "Risalah", jenis: "pukal", kuantiti: 10 })).body.data;
  await env.DB.prepare("UPDATE inventori_unit SET status = 'dilupus' WHERE id = ?").bind(a.units[2].id).run();
  const r = await stor.post("/api/inventori/label", { ids: [b.id, a.id] });
  expect(r.status).toBe(200);
  expect(r.body.data.map((l: any) => l.kod)).toEqual(["INV-0001-01", "INV-0001-02", "INV-0002"]);
  expect(r.body.data[0]).toEqual({ kod: "INV-0001-01", nama: "Khemah 10x10", kategori: "Khemah" });
});

it("sejarah pergerakan tidak boleh diubah (append-only)", async () => {
  await cipta();
  await expect(env.DB.prepare("UPDATE inventori_pergerakan SET catatan = 'ubah'").run()).rejects.toThrow(/tidak boleh diubah/);
});

it("ringkasan stor ikut kategori: bilangan item, unit & stok pukal", async () => {
  await cipta();
  await cipta({ nama: "Risalah", jenis: "pukal", kuantiti: 500 });
  const r = await ali.get("/api/inventori/ringkasan");
  expect(r.status).toBe(200);
  expect(r.body.data.kategori).toEqual([
    expect.objectContaining({ nama: "Khemah", item: 2, unit: 3, unitTersedia: 3, unitDipinjam: 0, stokPukal: 500 }),
  ]);
  expect(r.body.data.jumlah).toMatchObject({ item: 2, unit: 3, stokPukal: 500 });
  expect(r.body.data.pinjaman).toEqual({ aktif: 0, lewat: 0, dimohon: 0 });
});
