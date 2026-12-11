import { beforeEach, expect, it } from "vitest";
import { tetapMasa } from "../src/lib/asas";
import { Klien, buatBahan, buatEvent, buatPengguna, db } from "./bantu";

let aliId: string, sitiId: string;

beforeEach(async () => {
  await buatPengguna({ email: "penyelaras@moh.gov.my", roles: ["penyelaras", "pegawai"] });
  aliId = (await buatPengguna({ email: "ali@moh.gov.my", name: "Ali", roles: ["pegawai"] })).id;
  sitiId = (await buatPengguna({ email: "siti@moh.gov.my", name: "Siti", roles: ["pegawai"] })).id;
});

const hari = (n: number, jam = 0) => new Date(Date.now() + n * 86400000 + jam * 3600000).toISOString();

it("pegawai: event akan datang, tugasan tertunggak dan bahan terbaru", async () => {
  const asas = { pic_id: aliId, dicipta_oleh: aliId };
  await buatEvent({ ...asas, nama: "Akan datang (PIC)" });
  const siti = await buatEvent({ nama: "Siti terlibat", pic_id: sitiId, dicipta_oleh: sitiId });
  await db().prepare("INSERT INTO event_pegawai (event_id, user_id) VALUES (?, ?)").bind(siti, aliId).run();
  await buatEvent({ nama: "Orang lain", pic_id: sitiId, dicipta_oleh: sitiId });
  await buatEvent({ ...asas, nama: "Perlu laporan", mula: hari(-2), tamat: hari(-2, 2) });
  await buatEvent({ ...asas, nama: "Ditolak", status: "ditolak", sebab: "Tukar tarikh", disemak_pada: hari(0) });
  await buatBahan({ tajuk: "Bahan ditolak", status: "ditolak", sebab: "Kabur", disemak_pada: hari(0), dimuat_naik_oleh: aliId });
  await buatBahan({ tajuk: "Draf", status: "draf", upload_id: "x", dimuat_naik_oleh: aliId });
  await buatBahan({ tajuk: "Lulus", status: "diluluskan", disemak_pada: hari(0), dimuat_naik_oleh: sitiId });

  const r = await (await new Klien().sebagai("ali@moh.gov.my")).get("/api/dashboard");
  expect(r.status).toBe(200);
  const d = r.body.data;
  expect(d.eventAkanDatang.map((e: { nama: string }) => e.nama)).toEqual(["Akan datang (PIC)", "Siti terlibat"]);
  expect(d.tugasan.map((t: { jenis: string; event: { nama: string } | null; bahan: { tajuk: string } | null }) =>
    `${t.jenis}:${t.event?.nama ?? t.bahan?.tajuk}`))
    .toEqual(["laporan:Perlu laporan", "event_ditolak:Ditolak", "bahan_ditolak:Bahan ditolak", "upload_tak_siap:Draf"]);
  expect(d.bahanTerbaru.map((b: { tajuk: string }) => b.tajuk)).toEqual(["Lulus"]);
  expect(d.penyelaras).toBeNull();
  expect((await (await new Klien().sebagai("siti@moh.gov.my")).get("/api/dashboard")).body.data.tugasan).toHaveLength(0);
});

it("penyelaras: menunggu kelulusan, laporan lewat, event minggu ini", async () => {
  const k = await new Klien().sebagai("penyelaras@moh.gov.my");
  tetapMasa("2026-12-09T02:00:00Z"); // Rabu 10:00 MYT
  const asas = { pic_id: aliId, dicipta_oleh: aliId };
  await buatEvent({ ...asas, nama: "Cadangan 1", status: "cadangan", mula: "2026-12-11T01:00:00Z", tamat: "2026-12-11T04:00:00Z" });
  await buatEvent({ ...asas, nama: "Minggu ini", mula: "2026-12-11T01:00:00Z", tamat: "2026-12-11T05:00:00Z" });
  await buatEvent({ ...asas, nama: "Minggu depan", mula: "2026-12-15T01:00:00Z", tamat: "2026-12-15T05:00:00Z" });
  await buatEvent({ ...asas, nama: "Lewat lapor", mula: "2026-12-08T01:00:00Z", tamat: "2026-12-08T05:00:00Z" });
  await buatBahan({ tajuk: "Tunggu", dimuat_naik_oleh: aliId });
  await buatBahan({ tajuk: "Draf", status: "draf", dimuat_naik_oleh: aliId });

  const p = (await k.get("/api/dashboard")).body.data.penyelaras;
  expect(p.eventMenunggu.jumlah).toBe(1);
  expect(p.eventMenunggu.senarai[0].nama).toBe("Cadangan 1");
  expect(p.bahanMenunggu.jumlah).toBe(1);
  expect(p.bahanMenunggu.senarai[0].tajuk).toBe("Tunggu");
  expect(p.laporanLewat.jumlah).toBe(1);
  expect(p.laporanLewat.senarai[0].nama).toBe("Lewat lapor");
  expect(p.eventMingguIni.map((e: { nama: string }) => e.nama)).toEqual(["Lewat lapor", "Minggu ini"]);
});

it("tanpa sesi → 401", async () => {
  expect((await new Klien().get("/api/dashboard")).status).toBe(401);
});
