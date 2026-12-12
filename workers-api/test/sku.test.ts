import { describe, expect, it } from "vitest";
import { tahunKini } from "../src/lib/sku";
import { Klien, buatBahan, buatEvent, buatPengguna, db, idRujukan } from "./bantu";

/** Port SkuTest: kiraan automatik (rekod disahkan, zon waktu Malaysia), sasaran, petunjuk, akses. */

const MYT = (s: string) => new Date(`${s.replace(" ", "T")}:00+08:00`).toISOString();

async function sediakan() {
  const pyl = await buatPengguna({ name: "Penyelaras", roles: ["penyelaras", "pegawai"] });
  const ali = await buatPengguna({ name: "Ali", roles: ["pegawai"] });
  const siti = await buatPengguna({ name: "Siti", roles: ["pegawai"] });
  return {
    pyl, ali, siti,
    penyelaras: await new Klien().sebagai(pyl.email),
    kAli: await new Klien().sebagai(ali.email),
    kSiti: await new Klien().sebagai(siti.email),
  };
}

async function event(jenis: string, mulaMyt: string, pic: string, pegawai: string[] = [], status = "selesai", peserta: number | null = null) {
  const mula = MYT(mulaMyt);
  const id = await buatEvent({
    nama: `${jenis} ${mulaMyt}`, jenis_event_id: await idRujukan("jenis_event", jenis), mula,
    tamat: new Date(Date.parse(mula) + 3 * 3600000).toISOString(), status, pic_id: pic, dicipta_oleh: pic,
  });
  for (const u of pegawai) await db().prepare("INSERT INTO event_pegawai (event_id, user_id) VALUES (?, ?)").bind(id, u).run();
  if (peserta !== null) {
    await db().prepare("INSERT INTO event_laporan (event_id, peserta_sebenar, ringkasan, dihantar_oleh, created_at, updated_at) VALUES (?,?,?,?,?,?)")
      .bind(id, peserta, "ok", pic, mula, mula).run();
  }
  return id;
}

const bahan = (u: string, jenis: string, status: string, tarikh = "2026-05-10", deleted_at: string | null = null) =>
  buatBahan({ jenis, status, tarikh, dimuat_naik_oleh: u, deleted_at });

/** Baris SKU ikut kod petunjuk. */
async function ikutKod(rows: { petunjukId: number }[]) {
  const kod = new Map((await db().prepare("SELECT id, kod FROM sku_petunjuk").all<{ id: number; kod: string }>()).results.map((r) => [r.id, r.kod]));
  return Object.fromEntries(rows.map((r) => [kod.get(r.petunjukId)!, r as any]));
}
const capai = (o: Record<string, { pencapaian: number }>) => Object.fromEntries(Object.entries(o).map(([k, v]) => [k, v.pencapaian]));
const idKod = async (kod: string) => (await db().prepare("SELECT id FROM sku_petunjuk WHERE kod = ?").bind(kod).first<{ id: number }>())!.id;

describe("sku", () => {
  it("kiraan automatik sepadan dengan kiraan manual (rekod disahkan sahaja, ikut zon waktu Malaysia)", async () => {
    const { ali, siti, kAli, kSiti, penyelaras } = await sediakan();
    await event("Pameran", "2026-03-10 09:00", ali.id, [siti.id], "selesai", 120);
    await event("Ceramah", "2026-12-31 23:30", siti.id, [ali.id], "selesai", 40); // masih 2026 (MYT)
    await event("Pameran", "2026-06-01 09:00", ali.id, [ali.id], "selesai", 60); // PIC juga tersenarai: dikira sekali
    await event("Pameran", "2026-07-01 09:00", ali.id, [], "diluluskan"); // belum Selesai
    await event("Dialog", "2026-08-01 09:00", ali.id, [], "dibatalkan");
    await event("Dialog", "2027-01-01 00:30", ali.id, [], "selesai", 99); // 2027 (MYT), walaupun UTC masih 2026
    await bahan(ali.id, "poster", "diluluskan");
    await bahan(ali.id, "gambar", "diluluskan", "2026-11-02");
    await bahan(ali.id, "gambar", "menunggu");
    await bahan(ali.id, "gambar", "diluluskan", "2026-05-10", new Date().toISOString()); // dipadam
    await bahan(ali.id, "video", "diluluskan", "2025-12-31"); // tahun lain
    await bahan(siti.id, "video", "diluluskan");

    const r = await kAli.get("/api/sku?tahun=2026");
    expect(r.status).toBe(200);
    const a = await ikutKod(r.body.data);
    expect(capai(a)).toEqual({ "SKU-01": 2, "SKU-02": 3, "SKU-03": 2, "SKU-04": 1, "SKU-05": 0, "SKU-06": 2, "SKU-07": 180 });
    expect(a["SKU-02"].bulanan).toEqual([0, 0, 1, 0, 0, 1, 0, 0, 0, 0, 0, 1]);
    expect(a["SKU-06"].bulanan[4]).toBe(1);
    expect(a["SKU-01"].sasaran).toBeNull();

    const s = await ikutKod((await kSiti.get("/api/sku?tahun=2026")).body.data);
    expect(capai(s)).toEqual({ "SKU-01": 1, "SKU-02": 2, "SKU-03": 1, "SKU-04": 1, "SKU-05": 0, "SKU-06": 1, "SKU-07": 40 });

    const t27 = await ikutKod((await kAli.get("/api/sku?tahun=2027")).body.data);
    expect(t27["SKU-05"].pencapaian).toBe(1);
    expect(t27["SKU-07"].pencapaian).toBe(99);

    // Semua pegawai: angka sama
    const all = await penyelaras.get("/api/sku/semua?tahun=2026");
    expect(all.status).toBe(200);
    const row = all.body.pegawai.find((p: { name: string }) => p.name === "Ali");
    expect(capai(await ikutKod(row.nilai))).toEqual(capai(a));
  });

  it("sasaran lalai & khusus pegawai; peratus; padam khusus kembali ke lalai", async () => {
    const { ali, siti, kAli, kSiti, penyelaras } = await sediakan();
    await event("Pameran", "2026-03-10 09:00", ali.id);
    await event("Pameran", "2026-04-10 09:00", ali.id);
    await event("Ceramah", "2026-04-11 09:00", siti.id);
    const p1 = await idKod("SKU-01");

    let r = await penyelaras.put("/api/sku/sasaran", { tahun: 2026, nilai: [
      { petunjukId: p1, userId: null, sasaran: 4 },
      { petunjukId: p1, userId: ali.id, sasaran: 5 },
    ] });
    expect(r.status, JSON.stringify(r.body)).toBe(200);
    expect(r.body.lalai[String(p1)]).toBe(4);
    expect(r.body.khusus[ali.id][String(p1)]).toBe(5);

    // simpan semula: tiada pendua
    r = await penyelaras.put("/api/sku/sasaran", { tahun: 2026, nilai: [{ petunjukId: p1, userId: null, sasaran: 4 }] });
    expect(r.status).toBe(200);
    expect((await db().prepare("SELECT COUNT(*) n FROM sku_sasaran").first<{ n: number }>())!.n).toBe(2);

    const a = await ikutKod((await kAli.get("/api/sku?tahun=2026")).body.data);
    expect([a["SKU-01"].sasaran, a["SKU-01"].peratus]).toEqual([5, 40]);
    const s = await ikutKod((await kSiti.get("/api/sku?tahun=2026")).body.data);
    expect([s["SKU-01"].sasaran, s["SKU-01"].peratus]).toEqual([4, 25]);
    // Tahun lain tiada sasaran
    expect((await ikutKod((await kAli.get("/api/sku?tahun=2027")).body.data))["SKU-01"].sasaran).toBeNull();

    await penyelaras.put("/api/sku/sasaran", { tahun: 2026, nilai: [{ petunjukId: p1, userId: ali.id, sasaran: null }] });
    expect((await ikutKod((await kAli.get("/api/sku?tahun=2026")).body.data))["SKU-01"].sasaran).toBe(4);

    r = await penyelaras.put("/api/sku/sasaran", { tahun: 2026, nilai: [
      { petunjukId: p1, userId: "bukan-pegawai", sasaran: 1 },
      { petunjukId: p1, userId: null, sasaran: -1 },
    ] });
    expect(r.status).toBe(422);
    expect(Object.keys(r.body.errors)).toEqual(expect.arrayContaining(["nilai.0.userId", "nilai.1.sasaran"]));
  });

  it("petunjuk boleh dikonfigurasi: tambah ikut jenis bahan, kod unik, nyahaktif", async () => {
    const { ali, kAli, penyelaras } = await sediakan();
    await bahan(ali.id, "poster", "diluluskan");
    await bahan(ali.id, "gambar", "diluluskan");
    const res = await penyelaras.post("/api/sku/petunjuk", {
      kod: "SKU-08", nama: "Bil. poster dihasilkan", formula: "bahan_dihasilkan", jenisBahan: "poster",
      jenisEventId: await idRujukan("jenis_event", "Pameran"), // diabaikan untuk formula bahan
    });
    expect(res.status, JSON.stringify(res.body)).toBe(201);
    expect(res.body.data.jenisEventId).toBeNull();
    expect(res.body.data.susunan).toBe(8);
    expect(res.body.data.keterangan).toBe("Bahan Diluluskan dimuat naik — jenis poster");
    const id = res.body.data.id;
    expect((await ikutKod((await kAli.get("/api/sku?tahun=2026")).body.data))["SKU-08"].pencapaian).toBe(1);
    expect(await db().prepare("SELECT entiti_id, data FROM audit_logs WHERE tindakan = 'sku.petunjuk_cipta'").first())
      .toEqual({ entiti_id: String(id), data: JSON.stringify({ kod: "SKU-08", nama: "Bil. poster dihasilkan" }) });

    let r = await penyelaras.post("/api/sku/petunjuk", { kod: "SKU-08", nama: "x", formula: "event_pic" });
    expect(r.status).toBe(422);
    expect(r.body.errors.kod).toEqual(["Kod petunjuk sudah digunakan."]);
    r = await penyelaras.post("/api/sku/petunjuk", { kod: "X", nama: "x", formula: "manual" });
    expect(r.status).toBe(422);
    expect(r.body.errors.formula).toBeTruthy();

    r = await penyelaras.put(`/api/sku/petunjuk/${id}`, {
      kod: "SKU-08", nama: "Bil. poster dihasilkan", formula: "bahan_dihasilkan", jenisBahan: "poster", aktif: false,
    });
    expect(r.status, JSON.stringify(r.body)).toBe(200);
    expect(r.body.data.aktif).toBe(false);
    expect((await ikutKod((await kAli.get("/api/sku?tahun=2026")).body.data))["SKU-08"]).toBeUndefined();
    // senarai urus masih memaparkan petunjuk tidak aktif
    const urus = await penyelaras.get("/api/sku/petunjuk");
    expect(urus.body.data.map((p: { kod: string }) => p.kod)).toContain("SKU-08");
    expect(urus.body.formula).toHaveLength(4);
    expect((await penyelaras.put("/api/sku/petunjuk/99999", { kod: "Z", nama: "z", formula: "event_pic" })).status).toBe(404);
  });

  it("akses: pegawai hanya SKU sendiri; penyelaras boleh lihat sesiapa", async () => {
    const { siti, kAli, penyelaras } = await sediakan();
    const r = await kAli.get("/api/sku");
    expect(r.status).toBe(200);
    expect(r.body.pegawai.name).toBe("Ali");
    expect(r.body.kebenaran.semua).toBe(false);
    expect(r.body.tahun).toBe(tahunKini());
    expect((await kAli.get(`/api/sku?userId=${siti.id}`)).status).toBe(403);
    for (const url of ["/api/sku/semua", "/api/sku/petunjuk", "/api/sku/sasaran", "/api/sku/eksport?tahun=2026"]) {
      expect((await kAli.get(url)).status, url).toBe(403);
    }
    expect((await kAli.put("/api/sku/sasaran", { tahun: 2026, nilai: [] })).status).toBe(403);
    const s = await penyelaras.get(`/api/sku?userId=${siti.id}`);
    expect(s.status).toBe(200);
    expect(s.body.pegawai.name).toBe("Siti");
    expect((await penyelaras.get("/api/sku?userId=01xxxxxxxxxxxxxxxxxxxxxxxx")).status).toBe(404);
    expect((await kAli.get("/api/sku?tahun=1999")).status).toBe(422);
  });
});
