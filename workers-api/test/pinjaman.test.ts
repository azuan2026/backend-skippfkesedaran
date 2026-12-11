import { env } from "cloudflare:workers";
import { beforeEach, expect, it } from "vitest";
import { tetapMasa } from "../src/lib/asas";
import { jalankanJadual } from "../src/lib/cron";
import { notifikasiHarian, semakLewat } from "../src/lib/jadual";
import { Klien, buatEvent, buatPengguna, idRujukan, kiraAudit, kosongkanNotifikasi, notifikasi } from "./bantu";

let stor: Klien, penyelaras: Klien, ali: Klien, siti: Klien;
let aliId: string, storId: string;
let item: (jenis: "berunit" | "pukal", qty: number, nama?: string) => Promise<any>;
let mohon: (k: Klien, items: { itemId: string; kuantiti: number }[], dari?: string, hingga?: string, o?: Record<string, unknown>) =>
  Promise<{ status: number; body: any }>;

const status = async (id: string) => (await env.DB.prepare("SELECT status FROM pinjaman WHERE id = ?").bind(id).first<{ status: string }>())!.status;
const unitStatus = async (id: string) => (await env.DB.prepare("SELECT status FROM inventori_unit WHERE id = ?").bind(id).first<{ status: string }>())!.status;
const stok = async (id: string) => (await env.DB.prepare("SELECT kuantiti FROM inventori_item WHERE id = ?").bind(id).first<{ kuantiti: number }>())!.kuantiti;

beforeEach(async () => {
  tetapMasa("2026-12-09T02:00:00Z"); // Rabu 10:00 MYT
  storId = (await buatPengguna({ email: "stor@moh.gov.my", name: "Pengurus Stor", roles: ["pengurus_stor", "pegawai"] })).id;
  await buatPengguna({ email: "penyelaras@moh.gov.my", name: "Penyelaras", roles: ["penyelaras", "pegawai"] });
  aliId = (await buatPengguna({ email: "ali@moh.gov.my", name: "Ali", roles: ["pegawai"] })).id;
  await buatPengguna({ email: "siti@moh.gov.my", name: "Siti", roles: ["pegawai"] });
  [stor, penyelaras, ali, siti] = (await Promise.all(
    ["stor", "penyelaras", "ali", "siti"].map((n) => new Klien().sebagai(`${n}@moh.gov.my`)),
  )) as [Klien, Klien, Klien, Klien];
  const kat = await idRujukan("kategori_inventori");
  item = async (jenis, qty, nama = "Khemah") => {
    const r = await stor.post("/api/inventori", { nama, kategoriId: kat, jenis, kuantiti: qty });
    expect(r.status).toBe(201);
    return r.body.data;
  };
  mohon = (k, items, dari = "2026-12-10", hingga = "2026-12-12", o = {}) =>
    k.post("/api/pinjaman", { tujuan: "Pameran di sekolah", tarikhAmbil: dari, tarikhPulang: hingga, item: items, ...o });
});

it("aliran penuh: mohon → lulus → keluar (imbas unit) → bergerak → pulang (satu rosak) → selesai", async () => {
  const khemah = await item("berunit", 3);
  const risalah = await item("pukal", 500, "Risalah");
  const m = await mohon(ali, [{ itemId: khemah.id, kuantiti: 2 }, { itemId: risalah.id, kuantiti: 200 }]);
  expect(m.status, JSON.stringify(m.body)).toBe(201);
  const p = m.body.data;
  expect(p).toMatchObject({
    kod: "PJ-2026-0001", status: "dimohon", pemohon: { id: aliId, name: "Ali" }, tarikhAmbil: "2026-12-10",
    ringkasanItem: [{ nama: "Khemah", kuantiti: 2 }, { nama: "Risalah", kuantiti: 200 }],
    kebenaran: { edit: true, semak: false, batal: true, keluar: false, pulang: false },
  });
  expect(p.id).toMatch(/^[0-9a-z]{26}$/);

  // Pegawai & stor tak boleh lulus; penyelaras boleh
  expect((await ali.post(`/api/pinjaman/${p.id}/lulus`)).status).toBe(403);
  expect((await stor.post(`/api/pinjaman/${p.id}/keluar`, { unitIds: [], pukal: [] })).status).toBe(403);
  const l = await penyelaras.post(`/api/pinjaman/${p.id}/lulus`);
  expect(l.status).toBe(200);
  expect(l.body.data).toMatchObject({ status: "diluluskan", kebenaran: { semak: false }, penyemak: { name: "Penyelaras" } });

  // Stor imbas: unit item lain ditolak
  const lain = await item("berunit", 1, "TV");
  const x = await stor.post(`/api/pinjaman/${p.id}/keluar`, { unitIds: [lain.units[0].id], pukal: [] });
  expect(x.status).toBe(422);
  expect(x.body.message).toBe(`${lain.units[0].kod} bukan sebahagian daripada pinjaman ini.`);

  const baris = Object.fromEntries(p.baris.map((b: any) => [b.item.jenis, b]));
  const [u1, u2] = [khemah.units[0].id, khemah.units[1].id];
  const k = await stor.post(`/api/pinjaman/${p.id}/keluar`, { unitIds: [u1, u2], pukal: [{ barisId: baris.pukal.id, kuantiti: 200 }] });
  expect(k.status, JSON.stringify(k.body)).toBe(200);
  expect(k.body.data).toMatchObject({ status: "dikeluarkan", kebenaran: { pulang: true }, pengeluar: { name: "Pengurus Stor" } });
  expect(k.body.data.baris.find((b: any) => b.item.jenis === "berunit")).toMatchObject({ keluar: 2, selesai: false });
  expect(await unitStatus(u1)).toBe("dipinjam");
  expect(await stok(risalah.id)).toBe(300);

  const d = await ali.get(`/api/inventori/${khemah.id}`);
  expect(d.body.data.units[0].pinjaman).toMatchObject({ kod: "PJ-2026-0001", tarikhPulang: "2026-12-12", status: "dikeluarkan" });
  expect(d.body.data.units[2].pinjaman).toBeNull();
  expect((await stor.get(`/api/pinjaman/unit/${u1}`)).body.data.id).toBe(p.id);

  const board = await siti.get("/api/pinjaman/bergerak");
  expect(board.body.data).toHaveLength(1);
  expect(board.body.data[0].baris).toHaveLength(2);

  // Pulang berperingkat: u1 baik dahulu
  const r1 = await stor.post(`/api/pinjaman/${p.id}/pulang`, { unit: [{ unitId: u1, keadaan: "baik" }], pukal: [] });
  expect(r1.status).toBe(200);
  expect(r1.body.data.status).toBe("dikeluarkan");
  // Unit yang sudah dipulangkan tak boleh dipulangkan lagi
  const r1b = await stor.post(`/api/pinjaman/${p.id}/pulang`, { unit: [{ unitId: u1, keadaan: "baik" }], pukal: [] });
  expect(r1b.status).toBe(422);
  expect(r1b.body.message).toBe("Unit INV-0001-01 tiada dalam senarai barang yang belum dipulangkan.");

  const r2 = await stor.post(`/api/pinjaman/${p.id}/pulang`, {
    unit: [{ unitId: u2, keadaan: "rosak", catatan: "Kanvas koyak" }], pukal: [{ barisId: baris.pukal.id, kuantiti: 150 }],
  });
  expect(r2.status).toBe(200);
  expect(r2.body.data.status).toBe("dipulangkan");
  expect(r2.body.data.dipulangkanPada).not.toBeNull();
  expect(await unitStatus(u1)).toBe("dalam_stor");
  expect(await unitStatus(u2)).toBe("penyelenggaraan");
  expect(await stok(risalah.id)).toBe(450); // 50 terpakai

  const s = await stor.get(`/api/inventori/${khemah.id}/sejarah`);
  expect(s.body.data[0]).toMatchObject({ jenis: "pulang", ke: "penyelenggaraan", catatan: "PJ-2026-0001 · rosak: Kanvas koyak", pinjamanId: p.id });
  const sr = await stor.get(`/api/inventori/${risalah.id}/sejarah`);
  expect(sr.body.data[0]).toMatchObject({ jenis: "pulang", kuantiti: 150, catatan: "PJ-2026-0001 · 50 tidak dipulangkan (terpakai/hilang)" });
  expect(sr.body.data[1]).toMatchObject({ jenis: "keluar", kuantiti: -200 });
  expect((await stor.get("/api/pinjaman/bergerak")).body.data).toHaveLength(0);

  const audit = await env.DB.prepare("SELECT tindakan FROM audit_logs WHERE entiti = 'pinjaman' ORDER BY id").all<{ tindakan: string }>();
  expect(audit.results.map((a) => a.tindakan)).toEqual(["pinjaman.mohon", "pinjaman.lulus", "pinjaman.keluar", "pinjaman.pulang", "pinjaman.pulang"]);
});

it("item yang sama tidak boleh ditempah bertindih pada tarikh sama", async () => {
  const khemah = await item("berunit", 2);
  const a = (await mohon(ali, [{ itemId: khemah.id, kuantiti: 2 }], "2026-12-10", "2026-12-12")).body.data;
  expect((await penyelaras.post(`/api/pinjaman/${a.id}/lulus`)).status).toBe(200);

  // Bertindih 11 Dis → ditolak semasa mohon
  const x = await mohon(siti, [{ itemId: khemah.id, kuantiti: 1 }], "2026-12-11", "2026-12-11");
  expect(x.status).toBe(422);
  expect(x.body).toMatchObject({ error: "tidak_tersedia", kekurangan: [{ tersedia: 0, diminta: 1 }] });
  expect(x.body.message).toBe("Tidak cukup barang untuk tarikh ini: Khemah (diminta 1, tersedia 0)");
  // Hari pulang sama (12 Dis) juga bertindih
  expect((await mohon(siti, [{ itemId: khemah.id, kuantiti: 1 }], "2026-12-12", "2026-12-14")).status).toBe(422);
  // Selepas pulang → boleh
  expect((await mohon(siti, [{ itemId: khemah.id, kuantiti: 2 }], "2026-12-13", "2026-12-14")).status).toBe(201);

  const ada = async (d: string, h: string) =>
    (await siti.get(`/api/pinjaman/ketersediaan?dari=${d}&hingga=${h}`)).body.data.find((i: any) => i.id === khemah.id);
  expect((await ada("2026-12-11", "2026-12-11")).tersedia).toBe(0);
  expect(await ada("2026-12-20", "2026-12-21")).toMatchObject({ kapasiti: 2, ditempah: 0, tersedia: 2, kod: "INV-0001" });
  // Unit penyelenggaraan mengurangkan kapasiti
  await env.DB.prepare("UPDATE inventori_unit SET status = 'penyelenggaraan' WHERE id = ?").bind(khemah.units[0].id).run();
  expect((await ada("2026-12-20", "2026-12-21")).tersedia).toBe(1);
  // Pengecualian pinjaman sendiri (sunting)
  expect((await siti.get(`/api/pinjaman/ketersediaan?dari=2026-12-11&hingga=2026-12-11&kecualiId=${a.id}`)).body.data[0].tersedia).toBe(1);
  expect((await siti.get("/api/pinjaman/ketersediaan?dari=2026-12-12&hingga=2026-12-11")).body.errors.hingga)
    .toEqual(["Tarikh pulang mesti selepas tarikh ambil."]);
});

it("dua permohonan menunggu untuk unit terakhir: hanya kelulusan pertama berjaya", async () => {
  const tv = await item("berunit", 1, "TV");
  const a = (await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }])).body.data;
  const b = (await mohon(siti, [{ itemId: tv.id, kuantiti: 1 }])).body.data;
  expect((await penyelaras.post(`/api/pinjaman/${a.id}/lulus`)).status).toBe(200);
  const x = await penyelaras.post(`/api/pinjaman/${b.id}/lulus`);
  expect(x.status).toBe(409);
  expect(x.body.error).toBe("tidak_tersedia");
  expect(await status(b.id)).toBe("dimohon");
  // A dibatalkan → B boleh diluluskan
  const batal = await ali.post(`/api/pinjaman/${a.id}/batal`);
  expect(batal.body.data.status).toBe("dibatalkan");
  expect((await penyelaras.post(`/api/pinjaman/${b.id}/lulus`)).status).toBe(200);
});

it("kelulusan serentak: versi tempahan berubah di tengah jalan → 409, tiada perubahan", async () => {
  const tv = await item("berunit", 1, "TV");
  const a = (await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }])).body.data;
  await env.DB.prepare("INSERT INTO versi (kunci, n) VALUES ('tempah:cpf-pahang', 0)").run();
  const asal = env.DB.prepare.bind(env.DB);
  let sekali = false;
  // Naikkan versi tepat selepas pengendali membacanya (permintaan serentak).
  (env.DB as any).prepare = (sql: string) => {
    const s = asal(sql);
    if (!sekali && sql.startsWith("SELECT n FROM versi")) {
      sekali = true;
      return { bind: (...v: unknown[]) => ({ first: async () => {
        const r = await s.bind(...v).first();
        await asal("UPDATE versi SET n = n + 1 WHERE kunci = 'tempah:cpf-pahang'").run();
        return r;
      } }) };
    }
    return s;
  };
  try {
    const x = await penyelaras.post(`/api/pinjaman/${a.id}/lulus`);
    expect(x.status).toBe(409);
    expect(x.body.error).toBe("conflict");
  } finally {
    (env.DB as any).prepare = asal;
  }
  expect(await status(a.id)).toBe("dimohon");
  expect(await kiraAudit("pinjaman.lulus")).toBe(0);
  expect((await penyelaras.post(`/api/pinjaman/${a.id}/lulus`)).status).toBe(200);
});

it("pukal: kuantiti bertindih dikira, stok kembali selepas dipulangkan", async () => {
  const beg = await item("pukal", 100, "Beg kertas");
  const a = (await mohon(ali, [{ itemId: beg.id, kuantiti: 60 }])).body.data;
  expect((await penyelaras.post(`/api/pinjaman/${a.id}/lulus`)).status).toBe(200);
  expect((await mohon(siti, [{ itemId: beg.id, kuantiti: 50 }], "2026-12-11", "2026-12-11")).status).toBe(422);
  expect((await mohon(siti, [{ itemId: beg.id, kuantiti: 40 }], "2026-12-11", "2026-12-11")).status).toBe(201);
  // Keluar melebihi stok / diminta ditolak
  const x = await stor.post(`/api/pinjaman/${a.id}/keluar`, { unitIds: [], pukal: [{ barisId: a.baris[0].id, kuantiti: 61 }] });
  expect(x.status).toBe(422);
  expect(x.body.message).toBe("Beg kertas: melebihi kuantiti diminta (60).");
  expect((await stor.post(`/api/pinjaman/${a.id}/keluar`, { unitIds: [], pukal: [] })).body.message).toBe("Tiada barang diimbas atau dipilih.");
  expect((await stor.post(`/api/pinjaman/${a.id}/keluar`, { unitIds: [], pukal: [{ barisId: a.baris[0].id, kuantiti: 60 }] })).status).toBe(200);
  // Selepas dikeluarkan, minggu depan masih tersedia 100 (60 di luar akan kembali; tidak bertindih)
  const t = (await siti.get("/api/pinjaman/ketersediaan?dari=2026-12-20&hingga=2026-12-20")).body.data.find((i: any) => i.id === beg.id);
  expect(t.tersedia).toBe(100);
});

it("lewat automatik (cron setiap jam): status Lewat, menempah sehingga dipulangkan", async () => {
  const tv = await item("berunit", 1, "TV");
  const p = (await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }], "2026-12-10", "2026-12-11")).body.data;
  await penyelaras.post(`/api/pinjaman/${p.id}/lulus`);
  expect((await stor.post(`/api/pinjaman/${p.id}/keluar`, { unitIds: [tv.units[0].id], pukal: [] })).status).toBe(200);

  tetapMasa("2026-12-11T15:00:00Z"); // 11 Dis 23:00 MYT: belum lewat
  await jalankanJadual(env, new Date("2026-12-11T15:00:00Z"));
  expect(await status(p.id)).toBe("dikeluarkan");
  tetapMasa("2026-12-11T16:30:00Z"); // 12 Dis 00:30 MYT
  await jalankanJadual(env, new Date("2026-12-11T16:00:00Z"));
  expect(await status(p.id)).toBe("lewat");
  expect(await kiraAudit("pinjaman.lewat")).toBe(1);
  await semakLewat(env);
  expect(await kiraAudit("pinjaman.lewat")).toBe(1);

  // Sesi asal luput selepas 1.5 hari (had sesi 8 jam) → log masuk semula
  [stor, siti] = (await Promise.all(["stor", "siti"].map((n) => new Klien().sebagai(`${n}@moh.gov.my`)))) as [Klien, Klien];
  // Masih di luar → tarikh akan datang tidak tersedia
  expect((await mohon(siti, [{ itemId: tv.id, kuantiti: 1 }], "2026-12-20", "2026-12-20")).status).toBe(422);
  const r = await stor.post(`/api/pinjaman/${p.id}/pulang`, { unit: [{ unitId: tv.units[0].id, keadaan: "baik" }], pukal: [] });
  expect(r.body.data.status).toBe("dipulangkan");
  expect((await mohon(siti, [{ itemId: tv.id, kuantiti: 1 }], "2026-12-20", "2026-12-20")).status).toBe(201);
});

it("akses & pengesahan: pegawai lain tak nampak; tujuan/event wajib; tarikh terdahulu ditolak; tolak → sunting → hantar semula", async () => {
  const tv = await item("berunit", 1, "TV");
  const a = await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }], undefined, undefined, { tujuan: null });
  expect(a.status).toBe(422);
  expect(a.body.errors.tujuan).toEqual(["Pilih event atau nyatakan tujuan pinjaman."]);
  const b = await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }], "2026-12-08", "2026-12-10");
  expect(b.body.errors.tarikhAmbil).toEqual(["Tarikh ambil tidak boleh sebelum hari ini."]);
  const c = await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }, { itemId: tv.id, kuantiti: 1 }], "2026-12-12", "2026-12-10");
  expect(c.body.errors).toMatchObject({ tarikhPulang: ["Tarikh pulang mesti sama atau selepas tarikh ambil."], "item.1.itemId": ["Item yang sama dipilih dua kali."] });
  expect((await mohon(ali, [])).body.errors.item).toEqual(["Pilih sekurang-kurangnya satu item."]);
  expect((await mohon(ali, [{ itemId: "tiada", kuantiti: 1 }])).body.errors.item).toEqual(["Ada item yang tidak wujud."]);

  const p = (await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }])).body.data;
  expect((await siti.get(`/api/pinjaman/${p.id}`)).status).toBe(404);
  expect((await siti.get("/api/pinjaman?paparan=semua")).body.total).toBe(0);
  expect((await stor.get("/api/pinjaman?paparan=semua")).body.total).toBe(1);
  expect((await penyelaras.get("/api/pinjaman?paparan=semakan")).body.total).toBe(1);
  expect((await penyelaras.get("/api/pinjaman?paparan=semakan&q=ali")).body.total).toBe(1);
  expect((await penyelaras.get("/api/pinjaman?paparan=semakan&q=zzz")).body.total).toBe(0);
  expect((await ali.get("/api/pinjaman")).body).toMatchObject({ total: 1, pageSize: 20 });
  expect((await ali.get("/api/pinjaman?paparan=entah")).status).toBe(422);

  expect((await penyelaras.post(`/api/pinjaman/${p.id}/tolak`, {})).status).toBe(422);
  const t = await penyelaras.post(`/api/pinjaman/${p.id}/tolak`, { sebab: "Tukar tarikh" });
  expect(t.body.data).toMatchObject({ status: "ditolak", sebab: "Tukar tarikh", kebenaran: { edit: false } });
  expect((await ali.get(`/api/pinjaman/${p.id}`)).body.data.kebenaran.edit).toBe(true);
  const u = await ali.put(`/api/pinjaman/${p.id}`, {
    tujuan: "Pameran di sekolah", tarikhAmbil: "2026-12-15", tarikhPulang: "2026-12-16", item: [{ itemId: tv.id, kuantiti: 1 }],
  });
  expect(u.status).toBe(200);
  expect(u.body.data).toMatchObject({ status: "dimohon", sebab: null, penyemak: null, tarikhAmbil: "2026-12-15" });
  expect(await kiraAudit("pinjaman.hantar_semula")).toBe(1);
  // Stor tak boleh sunting permohonan orang lain
  expect((await stor.put(`/api/pinjaman/${p.id}`, {})).status).toBe(403);
});

it("pinjaman untuk event: event mesti boleh dilihat & aktif", async () => {
  const tv = await item("berunit", 1, "TV");
  const ev = await buatEvent({ nama: "Pameran Ubat", status: "diluluskan", pic_id: aliId, dicipta_oleh: aliId });
  const batal = await buatEvent({ nama: "Lama", status: "dibatalkan", pic_id: aliId, dicipta_oleh: aliId });
  const r = await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }], undefined, undefined, { tujuan: null, eventId: ev });
  expect(r.status).toBe(201);
  expect(r.body.data.event).toEqual({ id: ev, nama: "Pameran Ubat" });
  expect((await ali.get(`/api/pinjaman?eventId=${ev}`)).body.total).toBe(1);
  const x = await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }], undefined, undefined, { eventId: batal });
  expect(x.body.errors.eventId).toEqual(["Event tidak sah (mesti cadangan atau diluluskan)."]);
});

it("keputusan kelulusan pinjaman dimaklumkan kepada pemohon", async () => {
  const tv = await item("berunit", 2, "TV");
  const p = (await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }])).body.data;
  await penyelaras.post(`/api/pinjaman/${p.id}/lulus`);
  const [n] = await notifikasi(aliId, "KeputusanSemakan");
  expect(n!.subjek).toBe("[Bahan Kesedaran CPF] Permohonan pinjaman PJ-2026-0001 (Pameran di sekolah): diluluskan");
  expect(n!.baris[1]).toBe("Sila berhubung dengan Pengurus Stor untuk mengambil barang pada tarikh ambil.");
  expect(n!.data).toMatchObject({ jenis: "pinjaman", lulus: true });
  const q = (await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }])).body.data;
  expect(q.kod).toBe("PJ-2026-0002");
  await penyelaras.post(`/api/pinjaman/${q.id}/tolak`, { sebab: "Tiada" });
  expect((await notifikasi(aliId, "KeputusanSemakan"))[1]!.data).toMatchObject({ lulus: false, sebab: "Tiada" });
});

it("pinjaman lewat: pemohon & pengurus stor dimaklumkan, ulang setiap 3 hari; pengguna nyahaktif tidak", async () => {
  const stor2 = await buatPengguna({ email: "stor2@moh.gov.my", roles: ["pengurus_stor"], status: "nyahaktif" });
  const tv = await item("berunit", 1, "TV");
  const p = (await mohon(ali, [{ itemId: tv.id, kuantiti: 1 }], "2026-12-09", "2026-12-10", { tujuan: "Ceramah" })).body.data;
  await penyelaras.post(`/api/pinjaman/${p.id}/lulus`);
  expect((await stor.post(`/api/pinjaman/${p.id}/keluar`, { unitIds: [tv.units[0].id], pukal: [] })).status).toBe(200);
  await kosongkanNotifikasi();

  tetapMasa("2026-12-10T16:30:00Z"); // 11 Dis 00:30 MYT
  await semakLewat(env);
  expect(await status(p.id)).toBe("lewat");
  const [pemohon] = await notifikasi(aliId, "PinjamanLewat");
  expect(pemohon!.data).toMatchObject({ hari: 1, untukStor: false });
  expect((await notifikasi(storId, "PinjamanLewat"))[0]!.data.untukStor).toBe(true);
  expect(await notifikasi(stor2.id)).toHaveLength(0);
  expect(await notifikasi(undefined, "PinjamanLewat")).toHaveLength(2);

  await semakLewat(env); // setiap jam → tiada pendua
  tetapMasa("2026-12-12T16:30:00Z");
  await semakLewat(env);
  expect(await notifikasi(undefined, "PinjamanLewat")).toHaveLength(2);
  tetapMasa("2026-12-13T16:30:00Z"); // hari ke-4 → ulangan
  await notifikasiHarian(env);
  const semua = await notifikasi(undefined, "PinjamanLewat");
  expect(semua).toHaveLength(4);
  const akhir = (await notifikasi(aliId, "PinjamanLewat")).at(-1)!;
  expect(akhir.subjek).toBe(`[Bahan Kesedaran CPF] Pinjaman ${p.kod} lewat 4 hari`);
  expect(akhir.baris).toContain("• TV");
  expect(akhir.baris).toContain("Tarikh pulang: 10 Dis 2026 (lewat 4 hari)");
  expect(akhir.url).toMatch(new RegExp(`/pinjaman/${p.id}$`));
  expect((await notifikasi(storId, "PinjamanLewat")).at(-1)!.baris[0]).toBe(`Pinjaman **${p.kod}** oleh Ali belum dipulangkan sepenuhnya.`);
});
