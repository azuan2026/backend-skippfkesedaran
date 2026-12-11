import { beforeEach, expect, it } from "vitest";
import { tetapMasa } from "../src/lib/asas";
import { notifikasiHarian } from "../src/lib/jadual";
import { julat } from "../src/lib/masa";
import { env } from "cloudflare:workers";
import { Klien, buatPengguna, idRujukan, kosongkanNotifikasi, notifikasi } from "./bantu";

let ali: Klien, siti: Klien, penyelaras: Klien;
let aliId: string, sitiId: string, abuId: string;
let event: (k: Klien, o?: Record<string, unknown>) => Promise<{ id: string; nama: string; mula: string; tamat: string; jenisEvent: { id: number }; daerah: { id: number } }>;

beforeEach(async () => {
  tetapMasa("2026-12-09T00:30:00Z"); // Rabu 08:30 MYT
  await buatPengguna({ email: "penyelaras@moh.gov.my", name: "Penyelaras", roles: ["penyelaras", "pegawai"] });
  aliId = (await buatPengguna({ email: "ali@moh.gov.my", name: "Ali", roles: ["pegawai"] })).id;
  sitiId = (await buatPengguna({ email: "siti@moh.gov.my", name: "Siti", roles: ["pegawai"] })).id;
  abuId = (await buatPengguna({ email: "abu@moh.gov.my", name: "Abu", roles: ["pegawai"] })).id;
  [ali, siti, penyelaras] = (await Promise.all(
    ["ali", "siti", "penyelaras"].map((n) => new Klien().sebagai(`${n}@moh.gov.my`)),
  )) as [Klien, Klien, Klien];
  const jenis = await idRujukan("jenis_event");
  const daerah = await idRujukan("daerah");
  event = async (k, o = {}) => {
    const r = await k.post("/api/events", {
      nama: "Pameran Kenali Ubat Anda", jenisEventId: jenis, mula: "2026-12-10T09:00:00+08:00", tamat: "2026-12-10T13:00:00+08:00",
      daerahId: daerah, tempat: "East Coast Mall", picId: aliId, pegawaiIds: [sitiId], ...o,
    });
    expect(r.status, JSON.stringify(r.body)).toBe(201);
    return r.body.data;
  };
});

it("format julat masa BM", () => {
  expect(julat("2026-12-10T01:00:00Z", "2026-12-10T05:00:00Z")).toBe("10 Dis 2026, 9:00 pagi – 1:00 petang");
  expect(julat("2026-12-10T11:30:00Z", "2026-12-11T04:00:00Z")).toBe("10 Dis 2026 7:30 malam – 11 Dis 2026 12:00 petang");
});

it("penugasan PIC & pegawai: dihantar kepada yang baru sahaja, bukan pelaku", async () => {
  const e = await event(ali);
  expect(await notifikasi(aliId, "TugasanEvent")).toHaveLength(0);
  const s = await notifikasi(sitiId, "TugasanEvent");
  expect(s).toHaveLength(1);
  expect(s[0]!.data.pic).toBe(false);

  await kosongkanNotifikasi();
  const r = await ali.put(`/api/events/${e.id}`, {
    nama: e.nama, jenisEventId: e.jenisEvent.id, mula: e.mula, tamat: e.tamat, daerahId: e.daerah.id, tempat: "East Coast Mall",
    picId: sitiId, pegawaiIds: [abuId, aliId],
  });
  expect(r.status).toBe(200);
  const kpdSiti = await notifikasi(sitiId, "TugasanEvent");
  expect(kpdSiti.map((n) => n.data.pic)).toEqual([true]);
  expect((await notifikasi(abuId, "TugasanEvent")).map((n) => n.data.pic)).toEqual([false]);
  expect(await notifikasi(aliId, "TugasanEvent")).toHaveLength(0);

  const m = kpdSiti[0]!;
  expect(m.subjek).toContain("Anda PIC: Pameran Kenali Ubat Anda");
  expect(m.url).toBe(`http://localhost:3000/event/${e.id}`);
  expect(m.baris.join(" ")).toContain("10 Dis 2026, 9:00 pagi – 1:00 petang");
});

it("keputusan kelulusan event kepada pencipta", async () => {
  const e = await event(ali);
  expect((await penyelaras.post(`/api/events/${e.id}/tolak`, { sebab: "Tarikh bertembung" })).status).toBe(200);
  const n = await notifikasi(aliId, "KeputusanSemakan");
  expect(n).toHaveLength(1);
  expect(n[0]!.data).toMatchObject({ jenis: "event", lulus: false, sebab: "Tarikh bertembung" });
  expect(n[0]!.subjek).toContain("ditolak");
  expect(n[0]!.baris.join(" ")).toContain("Sebab: Tarikh bertembung");
});

it("peringatan event H-3 & H-1 dan laporan tertunggak, sekali sahaja setiap tempoh", async () => {
  const esok = await event(ali);
  const lusa3 = await event(ali, { nama: "Ceramah Sekolah", mula: "2026-12-12T09:00:00+08:00", tamat: "2026-12-12T12:00:00+08:00" });
  await event(ali, { nama: "Belum lulus" });
  for (const e of [esok, lusa3]) expect((await penyelaras.post(`/api/events/${e.id}/lulus`)).status).toBe(200);
  await kosongkanNotifikasi();

  await notifikasiHarian(env);
  const ingat = await notifikasi(undefined, "PeringatanEvent");
  expect(ingat.some((n) => n.user_id === aliId && n.data.eventId === esok.id && n.data.hari === 1)).toBe(true);
  expect(ingat.some((n) => n.user_id === sitiId && n.data.eventId === lusa3.id && n.data.hari === 3)).toBe(true);
  expect(await notifikasi()).toHaveLength(4);
  await notifikasiHarian(env); // dijalankan semula → tiada pendua
  expect(await notifikasi()).toHaveLength(4);

  // 11 Dis: event semalam belum ada laporan → PIC dimaklumkan
  await kosongkanNotifikasi();
  tetapMasa("2026-12-11T00:30:00Z");
  await notifikasiHarian(env);
  const lap = await notifikasi(undefined, "LaporanTertunggak");
  expect(lap.some((n) => n.user_id === aliId && n.data.eventId === esok.id && n.data.hari === 1)).toBe(true);
  expect(lap.some((n) => n.user_id === sitiId)).toBe(false);

  const kira = async () => (await notifikasi(aliId, "LaporanTertunggak")).filter((n) => n.data.eventId === esok.id).length;
  tetapMasa("2026-12-15T00:30:00Z");
  await notifikasiHarian(env);
  expect(await kira()).toBe(1);
  tetapMasa("2026-12-18T00:30:00Z"); // hari ke-8 → peringatan minggu kedua
  await notifikasiHarian(env);
  expect(await kira()).toBe(2);
  void siti;
});
