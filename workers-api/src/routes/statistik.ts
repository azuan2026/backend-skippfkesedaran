import { Hono } from "hono";
import { z } from "zod";
import { sekarang } from "../lib/asas";
import { audit } from "../lib/audit";
import { cawanganDari } from "../lib/event";
import { RalatHttp, kueri, sahkan } from "../lib/http";
import type { AppEnv, Ctx } from "../lib/jenis";
import { bezaHari, hariIniMyt, kiniMyt } from "../lib/masa";
import { penggunaWajib, peranan, wajibLogin } from "../lib/sesi";
import { JENIS_BAHAN_LABEL, helaianSku, statistik } from "../lib/statistik";
import { tahunKini } from "../lib/sku";
import { intL } from "../lib/sah";
import { Xlsx } from "../lib/xlsx";

/** Statistik penuh & eksport Excel (setara StatistikController) — Penyelaras & Superadmin. */

const YMD = /^\d{4}-\d{2}-\d{2}$/;
const tarikhSah = (s: string) => YMD.test(s) && !Number.isNaN(Date.parse(`${s}T00:00:00Z`)) && new Date(`${s}T00:00:00Z`).toISOString().startsWith(s);
const ymd = (mesej: string) => z.string().refine(tarikhSah, { error: mesej });

function julat(c: Ctx): [string, string] {
  const f = sahkan(z.object({
    dari: ymd("Tarikh mula tidak sah.").nullish(),
    hingga: ymd("Tarikh akhir tidak sah.").nullish(),
  }), kueri(c));
  const dari = f.dari ?? `${kiniMyt().getUTCFullYear()}-01-01`;
  const hingga = f.hingga ?? hariIniMyt();
  if (f.dari && f.hingga && f.hingga < f.dari) {
    throw new RalatHttp(422, { message: "Tarikh akhir mesti selepas tarikh mula.", errors: { hingga: ["Tarikh akhir mesti selepas tarikh mula."] } });
  }
  if (Math.abs(bezaHari(dari, hingga)) > 366 * 3) {
    throw new RalatHttp(422, { error: "julat", message: "Julat maksimum 3 tahun.", errors: { hingga: ["Julat maksimum 3 tahun."] } });
  }
  return [dari, hingga];
}

const caw = (c: Ctx) => cawanganDari(penggunaWajib(c), c.env);
const dijanaPada = () => {
  const k = kiniMyt();
  const p = (n: number) => String(n).padStart(2, "0");
  return `${p(k.getUTCDate())}/${p(k.getUTCMonth() + 1)}/${k.getUTCFullYear()} ${p(k.getUTCHours())}:${p(k.getUTCMinutes())}`;
};

export const laluanStatistik = new Hono<AppEnv>()
  .use(wajibLogin(), peranan("penyelaras", "superadmin"))

  .get("/", async (c) => {
    const [dari, hingga] = julat(c);
    return c.json({ data: await statistik(c.env.DB, caw(c), dari, hingga, sekarang()) });
  })

  /** Eksport Excel — angka daripada fungsi yang sama dengan paparan. */
  .get("/eksport", async (c) => {
    const [dari, hingga] = julat(c);
    const cawangan = caw(c);
    const d = await statistik(c.env.DB, cawangan, dari, hingga, sekarang());
    const r = d.ringkasan;
    const x = new Xlsx()
      .tambah("Ringkasan", [
        ["Perkara", "Nilai"],
        ["Julat tarikh", `${dari} hingga ${hingga}`],
        ["Event selesai (laporan dihantar)", r.eventSelesai],
        ["Event tamat, laporan belum dihantar", r.eventBelumLapor],
        ["Peserta dicapai", r.peserta],
        ["Bahan diluluskan", r.bahanDiluluskan],
        ["Muat turun bahan", r.muatTurun],
        ["Pinjaman barang dikeluarkan", r.pinjaman],
        ["Dijana pada", dijanaPada()],
      ])
      .tambah("Event ikut jenis", [["Jenis", "Bil. event", "Peserta"], ...d.eventIkutJenis.map((v) => [v.nama, v.n, v.peserta])])
      .tambah("Event ikut bulan", [["Bulan", "Bil. event", "Peserta"], ...d.eventIkutBulan.map((v) => [v.bulan, v.n, v.peserta])])
      .tambah("Event ikut daerah", [["Daerah", "Bil. event", "Peserta"], ...d.eventIkutDaerah.map((v) => [v.nama, v.n, v.peserta])])
      .tambah("Bahan ikut jenis", [["Jenis", "Bil. bahan diluluskan"], ...d.bahanIkutJenis.map((v) => [JENIS_BAHAN_LABEL[v.nama] ?? v.nama, v.n])])
      .tambah("Bahan paling dimuat turun", [["Bahan", "Jenis", "Muat turun"],
        ...d.bahanPopular.map((v) => [v.nama, JENIS_BAHAN_LABEL[v.jenis] ?? v.jenis, v.n])])
      .tambah("Inventori kerap dipinjam", [["Kod", "Item", "Bil. pinjaman", "Kuantiti dikeluarkan"],
        ...d.inventoriPopular.map((v) => [v.kod, v.nama, v.n, v.kuantiti])]);
    await helaianSku(x, c.env.DB, cawangan, Number(hingga.slice(0, 4)));
    await audit(c.env.DB, penggunaWajib(c).id, "statistik.eksport", "statistik", null, { dari, hingga });
    return x.respons(`statistik-kesedaran-${dari}-hingga-${hingga}.xlsx`);
  });

/** Eksport SKU semua pegawai bagi satu tahun (GET /api/sku/eksport). */
export async function eksportSku(c: Ctx) {
  const { tahun } = sahkan(z.object({
    tahun: intL("Tahun diperlukan.").pipe(z.number().min(2020, { error: "Tahun tidak sah." }).max(2100, { error: "Tahun tidak sah." })),
  }), { tahun: kueri(c).tahun ?? undefined });
  const x = new Xlsx();
  await helaianSku(x, c.env.DB, caw(c), tahun ?? tahunKini());
  await audit(c.env.DB, penggunaWajib(c).id, "sku.eksport", "sku", null, { tahun });
  return x.respons(`sku-${tahun}.xlsx`);
}
