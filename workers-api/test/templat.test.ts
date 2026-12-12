import { env } from "cloudflare:workers";
import { describe, expect, it } from "vitest";
import { Klien, buatPengguna, db } from "./bantu";

/** Port TemplatTest: muat naik (badan mentah → R2), versi, muat turun ikut versi, akses & fail berbahaya. */

const enc = new TextEncoder();
/** Fail .docx minimum (bermula dengan tandatangan ZIP). */
const docx = (teks = "v1") => {
  const b = enc.encode(`PK\x03\x04[Content_Types].xml<Types/>word/document.xml<w:document>${teks}</w:document>`);
  return b;
};

async function muatNaik(k: Klien, path: string, fail: Uint8Array, q: Record<string, string>) {
  return k.req("POST", `${path}?${new URLSearchParams(q)}`, {
    body: fail, headers: { "content-type": "application/octet-stream", "content-length": String(fail.length) },
  });
}

async function sediakan() {
  const pyl = await buatPengguna({ roles: ["penyelaras", "pegawai"] });
  const pgw = await buatPengguna({ roles: ["pegawai"] });
  const stor = await buatPengguna({ roles: ["pengurus_stor", "pegawai"] });
  return {
    penyelaras: await new Klien().sebagai(pyl.email),
    pegawai: await new Klien().sebagai(pgw.email),
    stor: await new Klien().sebagai(stor.email),
  };
}

async function bilObjek(prefix = "templat/") {
  return (await env.BAHAN.list({ prefix })).objects.length;
}

describe("templat", () => {
  it("penyelaras muat naik templat, versi baharu, pegawai muat turun ikut versi", async () => {
    const { penyelaras, pegawai } = await sediakan();
    const awal = await bilObjek(); // R2 tidak di-reset antara ujian
    const r = await muatNaik(penyelaras, "/api/templat", docx(), {
      tajuk: "Kertas Kerja Pameran", kategori: "kertas_kerja", keterangan: "Format standard CPF",
      catatan: "Versi asal", namaFail: "Kertas Kerja.docx",
    });
    expect(r.status, JSON.stringify(r.body)).toBe(201);
    expect(r.body.data.versi).toBe(1);
    expect(r.body.data.fail.format).toBe("docx");
    expect(r.body.data.kebenaran.urus).toBe(true);
    const t = r.body.data;
    expect(await bilObjek()).toBe(awal + 1);

    const v2 = await muatNaik(penyelaras, `/api/templat/${t.id}/versi`, docx("v2"), {
      catatan: "Tambah logo baharu", namaFail: "Kertas Kerja (2).docx",
    });
    expect(v2.status, JSON.stringify(v2.body)).toBe(200);
    expect(v2.body.data.versi).toBe(2);
    expect(v2.body.data.sejarahVersi).toHaveLength(2);
    expect(v2.body.data.sejarahVersi[0].catatan).toBe("Tambah logo baharu");
    expect(v2.body.data.fail.saiz).toBe(docx("v2").length);

    // Pegawai: senarai, butiran (tiada kebenaran urus), muat turun
    let s = await pegawai.get("/api/templat?kategori=kertas_kerja");
    expect(s.body.data).toHaveLength(1);
    expect(s.body.kebenaran.urus).toBe(false);
    expect(s.body.data[0].fail.versi).toBe(2);
    s = await pegawai.get("/api/templat?kategori=surat");
    expect(s.body.data).toHaveLength(0);
    s = await pegawai.get("/api/templat?q=pameran");
    expect(s.body.data).toHaveLength(1);
    expect((await pegawai.get(`/api/templat/${t.id}`)).body.data.kebenaran.urus).toBe(false);

    const url = (await pegawai.get(`/api/templat/${t.id}/muat-turun`)).body.data;
    expect(url.namaFail).toBe("Kertas Kerja Pameran v2.docx");
    const fail = await pegawai.get(url.url);
    expect(fail.status).toBe(200);
    expect(new TextDecoder().decode(fail.bait)).toContain("v2");
    expect(fail.headers.get("content-disposition")).toContain("attachment");

    const lama = (await pegawai.get(`/api/templat/${t.id}/muat-turun?versi=1`)).body.data;
    expect(lama.namaFail).toBe("Kertas Kerja Pameran.docx");
    expect(new TextDecoder().decode((await pegawai.get(lama.url)).bait)).toContain("v1");
    expect((await pegawai.get(`/api/templat/${t.id}/muat-turun?versi=9`)).status).toBe(404);
    expect((await pegawai.get(`/api/templat/${t.id}`)).body.data.muatTurun).toBe(2);

    const audit = await db().prepare("SELECT tindakan FROM audit_logs WHERE entiti = 'templat' ORDER BY id").all<{ tindakan: string }>();
    expect(audit.results.map((a) => a.tindakan)).toEqual(["templat.cipta", "templat.versi"]);
  });

  it("hanya penyelaras/superadmin boleh urus; fail berbahaya ditolak", async () => {
    const { penyelaras, pegawai, stor } = await sediakan();
    const awal = await bilObjek(); // R2 tidak di-reset antara ujian
    const q = { tajuk: "X", kategori: "surat", namaFail: "x.docx" };
    expect((await muatNaik(pegawai, "/api/templat", docx(), q)).status).toBe(403);
    expect((await muatNaik(stor, "/api/templat", docx(), q)).status).toBe(403);

    // .exe dinamakan semula .docx
    const exe = enc.encode(`MZ\x90\x00${"\x00".repeat(200)}This program cannot be run in DOS mode`);
    let r = await muatNaik(penyelaras, "/api/templat", exe, { tajuk: "Surat", kategori: "surat", namaFail: "surat.docx" });
    expect(r.status).toBe(422);
    expect(r.body.errors.fail).toBeTruthy();
    expect(await bilObjek()).toBe(awal); // objek yang menyamar dibuang semula

    // teks dinamakan .pdf
    r = await muatNaik(penyelaras, "/api/templat", enc.encode("hello"), { tajuk: "P", kategori: "lain", namaFail: "a.pdf" });
    expect(r.status).toBe(422);

    // sambungan tidak dibenarkan
    r = await muatNaik(penyelaras, "/api/templat", enc.encode("#!/bin/sh\necho hi"), { tajuk: "Skrip", kategori: "lain", namaFail: "a.sh" });
    expect(r.status).toBe(422);

    // tiada fail / kategori tak sah
    r = await penyelaras.req("POST", "/api/templat?tajuk=X&kategori=resepi");
    expect(r.status).toBe(422);
    expect(Object.keys(r.body.errors).sort()).toEqual(["fail", "kategori"]);

    // .txt dibenarkan
    r = await muatNaik(penyelaras, "/api/templat", enc.encode("Senarai semak"), { tajuk: "Senarai", kategori: "borang", namaFail: "senarai.txt" });
    expect(r.status).toBe(201);

    const t = (await muatNaik(penyelaras, "/api/templat", docx(), { tajuk: "Surat Jemputan", kategori: "surat", namaFail: "jemputan.docx" })).body.data;
    const put = await penyelaras.put(`/api/templat/${t.id}`, { tajuk: "Surat Jemputan Rasmi", kategori: "surat" });
    expect(put.status).toBe(200);
    expect(put.body.data.tajuk).toBe("Surat Jemputan Rasmi");
    expect((await pegawai.req("DELETE", `/api/templat/${t.id}`)).status).toBe(403);
    expect((await penyelaras.req("DELETE", `/api/templat/${t.id}`)).status).toBe(200);
    expect((await pegawai.get("/api/templat")).body.data.map((x: { tajuk: string }) => x.tajuk)).toEqual(["Senarai"]);
    expect((await pegawai.get(`/api/templat/${t.id}`)).status).toBe(404);
    expect(await bilObjek()).toBe(awal + 2); // padam lembut: fail kekal
  });

  it("kuota storan penuh menolak muat naik dan saiz templat dikira dalam penggunaan", async () => {
    const { penyelaras } = await sediakan();
    const ok = await muatNaik(penyelaras, "/api/templat", docx(), { tajuk: "A", kategori: "surat", namaFail: "a.docx" });
    expect(ok.status).toBe(201);
    const storan = await penyelaras.get("/api/storan");
    expect(storan.body.data.guna).toBe(docx().length);

    const r = await penyelaras.req("POST", `/api/templat?${new URLSearchParams({ tajuk: "B", kategori: "surat", namaFail: "b.docx" })}`, {
      body: docx(), headers: { "content-type": "application/octet-stream", "content-length": String(docx().length) }, env: { STORAN_KUOTA_GB: String(10 / 1024 ** 3) },
    });
    expect(r.status).toBe(422);
    expect(r.body.errors.fail[0]).toContain("Storan platform hampir penuh");
  });
});
