import { describe, expect, it } from "vitest";
import { kiniMyt } from "../src/lib/masa";
import { zip } from "../src/lib/xlsx";
import { Klien, buatBahan, buatEvent, buatPengguna, db, idRujukan } from "./bantu";

/** Port StatistikTest: statistik ikut julat (MYT), eksport Excel sepadan paparan, suntikan formula, akses. */

const MYT = (s: string) => new Date(`${s.replace(" ", "T")}:00+08:00`).toISOString();

/** Buka ZIP "stored" (format yang dijana lib/xlsx). */
function unzip(b: Uint8Array) {
  const v = new DataView(b.buffer, b.byteOffset, b.byteLength);
  const out: Record<string, string> = {};
  let p = 0;
  while (v.getUint32(p, true) === 0x04034b50) {
    expect(v.getUint16(p + 8, true)).toBe(0); // stored
    const saiz = v.getUint32(p + 18, true);
    const n = v.getUint16(p + 26, true);
    const x = v.getUint16(p + 28, true);
    const nama = new TextDecoder().decode(b.subarray(p + 30, p + 30 + n));
    out[nama] = new TextDecoder().decode(b.subarray(p + 30 + n + x, p + 30 + n + x + saiz));
    p += 30 + n + x + saiz;
  }
  return out;
}

const nyahXml = (s: string) => s.replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&quot;/g, '"').replace(/&amp;/g, "&");

/** Helaian → baris → nilai (nombor atau teks). */
function bacaXlsx(b: Uint8Array) {
  const f = unzip(b);
  const nama = [...f["xl/workbook.xml"]!.matchAll(/<sheet name="([^"]*)"/g)].map((m) => nyahXml(m[1]!));
  const out: Record<string, (string | number | null)[][]> = {};
  nama.forEach((n, i) => {
    out[n] = [...f[`xl/worksheets/sheet${i + 1}.xml`]!.matchAll(/<row r="\d+">(.*?)<\/row>/g)].map((r) => {
      const baris: (string | number | null)[] = [];
      for (const c of r[1]!.matchAll(/<c r="([A-Z]+)\d+"[^>]*>(?:<v>([^<]*)<\/v>|<is><t[^>]*>([^<]*)<\/t><\/is>)<\/c>/g)) {
        const kol = [...c[1]!].reduce((a, ch) => a * 26 + ch.charCodeAt(0) - 64, 0) - 1;
        while (baris.length < kol) baris.push(null);
        baris[kol] = c[2] !== undefined ? Number(c[2]) : nyahXml(c[3]!);
      }
      return baris;
    });
  });
  return { helaian: out, fail: f };
}

async function sediakan() {
  const pyl = await buatPengguna({ name: "Penyelaras", roles: ["penyelaras", "pegawai"] });
  const ali = await buatPengguna({ name: "Ali", roles: ["pegawai"] });
  return { ali, penyelaras: await new Klien().sebagai(pyl.email), kAli: await new Klien().sebagai(ali.email) };
}

async function event(pic: string, jenis: string, daerah: string, mulaMyt: string, peserta: number | null, status = "selesai") {
  const mula = MYT(mulaMyt);
  const id = await buatEvent({
    nama: `${jenis} ${mulaMyt}`, jenis_event_id: await idRujukan("jenis_event", jenis), daerah_id: await idRujukan("daerah", daerah),
    mula, tamat: new Date(Date.parse(mula) + 3 * 3600000).toISOString(), status, pic_id: pic, dicipta_oleh: pic,
  });
  if (peserta !== null) {
    await db().prepare("INSERT INTO event_laporan (event_id, peserta_sebenar, ringkasan, dihantar_oleh, created_at, updated_at) VALUES (?,?,?,?,?,?)")
      .bind(id, peserta, "ok", pic, mula, mula).run();
  }
  return id;
}

const akses = (bahan: string, user: string, jenis: string, padaMyt: string) =>
  db().prepare("INSERT INTO bahan_akses (bahan_id, user_id, jenis, created_at) VALUES (?,?,?,?)").bind(bahan, user, jenis, MYT(padaMyt)).run();

describe("statistik", () => {
  it("statistik ikut julat tarikh & eksport Excel sepadan dengan paparan", async () => {
    const { ali, penyelaras } = await sediakan();
    await event(ali.id, "Pameran", "Kuantan", "2026-01-15 09:00", 100);
    await event(ali.id, "Pameran", "Temerloh", "2026-03-02 09:00", 50);
    await event(ali.id, "Ceramah", "Kuantan", "2026-03-31 23:30", 30); // 31 Mac MYT — masuk Mac
    await event(ali.id, "Dialog", "Kuantan", "2026-04-01 09:00", 999); // luar julat
    await event(ali.id, "Ceramah", "Kuantan", "2026-02-01 09:00", null, "diluluskan"); // belum lapor
    await event(ali.id, "Ceramah", "Kuantan", "2026-02-02 09:00", null, "dibatalkan");
    const b = (jenis: string, tarikh: string, status = "diluluskan", tajuk = "Bahan") =>
      buatBahan({ jenis, tarikh, status, tajuk, dimuat_naik_oleh: ali.id });
    const poster = await b("poster", "2026-02-10", "diluluskan", "Poster Ubat Palsu");
    const video = await b("video", "2026-03-10", "diluluskan", "Video Iklan");
    await b("poster", "2026-02-11", "menunggu");
    await b("poster", "2026-05-01"); // luar julat
    await akses(poster, ali.id, "muat_turun", "2026-02-12 10:00");
    await akses(poster, ali.id, "muat_turun", "2026-02-13 10:00");
    await akses(poster, ali.id, "paparan", "2026-02-13 10:00"); // bukan muat turun
    await akses(video, ali.id, "zip", "2026-03-12 10:00");
    await akses(video, ali.id, "muat_turun", "2026-04-02 10:00"); // luar julat

    const res = await penyelaras.get("/api/statistik?dari=2026-01-01&hingga=2026-03-31");
    expect(res.status, JSON.stringify(res.body)).toBe(200);
    const d = res.body.data;
    expect(d.ringkasan).toEqual({ eventSelesai: 3, eventBelumLapor: 1, peserta: 180, bahanDiluluskan: 2, muatTurun: 3, pinjaman: 0 });
    expect(d.eventIkutJenis).toEqual([{ nama: "Pameran", n: 2, peserta: 150 }, { nama: "Ceramah", n: 1, peserta: 30 }]);
    expect(d.eventIkutBulan).toEqual([
      { bulan: "2026-01", n: 1, peserta: 100 }, { bulan: "2026-02", n: 0, peserta: 0 }, { bulan: "2026-03", n: 2, peserta: 80 },
    ]);
    expect(Object.fromEntries(d.eventIkutDaerah.map((x: { nama: string; n: number }) => [x.nama, x.n]))).toEqual({ Kuantan: 2, Temerloh: 1 });
    expect(d.bahanIkutJenis).toEqual([{ nama: "poster", n: 1 }, { nama: "video", n: 1 }]);
    expect(d.bahanPopular.map((x: { nama: string; n: number }) => [x.nama, x.n])).toEqual([["Poster Ubat Palsu", 2], ["Video Iklan", 1]]);
    expect(d.inventoriPopular).toEqual([]);

    // Eksport: angka sama
    const f = await penyelaras.get("/api/statistik/eksport?dari=2026-01-01&hingga=2026-03-31");
    expect(f.status).toBe(200);
    expect(f.headers.get("content-disposition")).toContain("statistik-kesedaran-2026-01-01-hingga-2026-03-31.xlsx");
    const { helaian: x, fail } = bacaXlsx(f.bait);
    expect(Object.keys(x)).toEqual(expect.arrayContaining(["Ringkasan", "Event ikut jenis", "Event ikut bulan", "SKU 2026"]));
    expect(fail["[Content_Types].xml"]).toContain("sheet8.xml");
    const ring = Object.fromEntries(x.Ringkasan!.map((r) => [r[0], r[1]]));
    expect([ring["Event selesai (laporan dihantar)"], ring["Peserta dicapai"], ring["Muat turun bahan"]]).toEqual([3, 180, 3]);
    expect(x["Event ikut jenis"]!.slice(1)).toEqual(d.eventIkutJenis.map((r: { nama: string; n: number; peserta: number }) => [r.nama, r.n, r.peserta]));
    expect(x["Event ikut bulan"]!.slice(1)).toEqual(d.eventIkutBulan.map((r: { bulan: string; n: number; peserta: number }) => [r.bulan, r.n, r.peserta]));
    const rowAli = x["SKU 2026"]!.find((r) => r[0] === "Ali")!;
    expect(rowAli[2]).toBe(4); // SKU-01 dikira bagi tahun penuh 2026 (termasuk Dialog April)
    expect(x["SKU 2026"]![0]![2]).toBe("SKU-01 Bil. event dikendalikan (sebagai PIC)");
    expect(await db().prepare("SELECT COUNT(*) n FROM audit_logs WHERE tindakan = 'statistik.eksport'").first()).toEqual({ n: 1 });
  });

  it("julat tidak sah & akses", async () => {
    const { penyelaras, kAli } = await sediakan();
    let r = await penyelaras.get("/api/statistik?dari=2026-03-01&hingga=2026-01-01");
    expect(r.status).toBe(422);
    expect(r.body.errors.hingga).toBeTruthy();
    expect((await penyelaras.get("/api/statistik?dari=2020-01-01&hingga=2026-01-01")).status).toBe(422);
    expect((await penyelaras.get("/api/statistik?dari=2026-13-01")).status).toBe(422);
    r = await penyelaras.get("/api/statistik");
    expect(r.status).toBe(200);
    expect(r.body.data.julat.dari).toBe(`${kiniMyt().getUTCFullYear()}-01-01`);
    expect((await kAli.get("/api/statistik")).status).toBe(403);
    expect((await kAli.get("/api/statistik/eksport")).status).toBe(403);
    expect((await kAli.get("/api/sku/eksport?tahun=2026")).status).toBe(403);
    const s = await penyelaras.get("/api/sku/eksport?tahun=2026");
    expect(s.status).toBe(200);
    expect(s.headers.get("content-disposition")).toContain("sku-2026.xlsx");
    expect(Object.keys(bacaXlsx(s.bait).helaian)).toEqual(["SKU 2026"]);
    expect((await penyelaras.get("/api/sku/eksport")).status).toBe(422);
  });

  it('eksport Excel: teks bermula "=" kekal teks, bukan formula', async () => {
    const { ali, penyelaras } = await sediakan();
    await event(ali.id, "Pameran", "Kuantan", "2026-01-15 09:00", 10);
    const tajuk = '=HYPERLINK("http://contoh.invalid","klik")';
    const b = await buatBahan({ jenis: "poster", tarikh: "2026-01-10", status: "diluluskan", tajuk, dimuat_naik_oleh: ali.id });
    await akses(b, ali.id, "muat_turun", "2026-01-11 10:00");
    const f = await penyelaras.get("/api/statistik/eksport?dari=2026-01-01&hingga=2026-01-31");
    expect(f.status).toBe(200);
    const { helaian, fail } = bacaXlsx(f.bait);
    const xml = Object.entries(fail).filter(([k]) => k.startsWith("xl/worksheets/")).map(([, v]) => v).join("");
    expect(xml).toContain("HYPERLINK");
    expect(xml).not.toContain("<f>");
    expect(helaian["Bahan paling dimuat turun"]![1]![0]).toBe(tajuk);
  });

  it("zip: CRC32 betul (fail boleh dibuka aplikasi lain)", () => {
    const b = zip([{ nama: "a.txt", data: new TextEncoder().encode("The quick brown fox jumps over the lazy dog") }]);
    expect(new DataView(b.buffer).getUint32(14, true)).toBe(0x414fa339);
  });
});
