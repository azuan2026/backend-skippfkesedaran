/**
 * Penjana .xlsx ringkas (setara App\Services\Xlsx): beberapa helaian, baris tajuk tebal, lebar lajur 20.
 * ZIP "stored" (tanpa mampatan) — fail statistik kecil, jadi kos CPU minimum dalam Worker.
 * Teks sentiasa sel teks sebaris (inlineStr): rentetan bermula "=" tidak pernah menjadi formula.
 */

type Sel = string | number | boolean | null | undefined;

const enc = new TextEncoder();

const CRC = (() => {
  const t = new Uint32Array(256);
  for (let n = 0; n < 256; n++) {
    let c = n;
    for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    t[n] = c >>> 0;
  }
  return t;
})();

function crc32(b: Uint8Array) {
  let c = 0xffffffff;
  for (let i = 0; i < b.length; i++) c = CRC[(c ^ b[i]!) & 0xff]! ^ (c >>> 8);
  return (c ^ 0xffffffff) >>> 0;
}

/** Arkib ZIP tanpa mampatan. */
export function zip(fail: { nama: string; data: Uint8Array }[]): Uint8Array {
  const bahagian: Uint8Array[] = [];
  const pusat: Uint8Array[] = [];
  let ofset = 0;
  for (const f of fail) {
    const nama = enc.encode(f.nama);
    const crc = crc32(f.data);
    const lh = new DataView(new ArrayBuffer(30));
    lh.setUint32(0, 0x04034b50, true);
    lh.setUint16(4, 20, true);
    lh.setUint16(6, 0x0800, true); // nama UTF-8
    lh.setUint32(14, crc, true);
    lh.setUint32(18, f.data.length, true);
    lh.setUint32(22, f.data.length, true);
    lh.setUint16(26, nama.length, true);
    bahagian.push(new Uint8Array(lh.buffer), nama, f.data);
    const ch = new DataView(new ArrayBuffer(46));
    ch.setUint32(0, 0x02014b50, true);
    ch.setUint16(4, 20, true);
    ch.setUint16(6, 20, true);
    ch.setUint16(8, 0x0800, true);
    ch.setUint32(16, crc, true);
    ch.setUint32(20, f.data.length, true);
    ch.setUint32(24, f.data.length, true);
    ch.setUint16(28, nama.length, true);
    ch.setUint32(42, ofset, true);
    pusat.push(new Uint8Array(ch.buffer), nama);
    ofset += 30 + nama.length + f.data.length;
  }
  const saizPusat = pusat.reduce((a, b) => a + b.length, 0);
  const akhir = new DataView(new ArrayBuffer(22));
  akhir.setUint32(0, 0x06054b50, true);
  akhir.setUint16(8, fail.length, true);
  akhir.setUint16(10, fail.length, true);
  akhir.setUint32(12, saizPusat, true);
  akhir.setUint32(16, ofset, true);
  const semua = [...bahagian, ...pusat, new Uint8Array(akhir.buffer)];
  const out = new Uint8Array(semua.reduce((a, b) => a + b.length, 0));
  let p = 0;
  for (const s of semua) {
    out.set(s, p);
    p += s.length;
  }
  return out;
}

const xml = (s: string) =>
  s.replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" })[c]!)
    // aksara kawalan tidak sah dalam XML 1.0
    .replace(/[\x00-\x08\x0b\x0c\x0e-\x1f]/g, "");

function lajur(i: number) {
  let s = "";
  for (let n = i + 1; n > 0; n = Math.floor((n - 1) / 26)) s = String.fromCharCode(65 + ((n - 1) % 26)) + s;
  return s;
}

function sel(v: Sel, ref: string, tebal: boolean) {
  const s = tebal ? ' s="1"' : "";
  if (v === null || v === undefined || v === "") return "";
  if (typeof v === "number" && Number.isFinite(v)) return `<c r="${ref}"${s}><v>${v}</v></c>`;
  if (typeof v === "boolean") return `<c r="${ref}"${s} t="b"><v>${v ? 1 : 0}</v></c>`;
  return `<c r="${ref}"${s} t="inlineStr"><is><t xml:space="preserve">${xml(String(v))}</t></is></c>`;
}

/** Nama helaian Excel: maks 31 aksara, tanpa : \ / ? * [ ] */
const namaHelaian = (n: string) => [...n.replace(/[:\\/?*[\]]/g, "-")].slice(0, 31).join("");

export class Xlsx {
  private helaian: { nama: string; baris: Sel[][] }[] = [];

  /** Baris pertama = tajuk lajur (tebal). */
  tambah(nama: string, baris: Sel[][]) {
    this.helaian.push({ nama: namaHelaian(nama), baris });
    return this;
  }

  bina(): Uint8Array {
    const h = this.helaian.length ? this.helaian : [{ nama: "Helaian1", baris: [] }];
    const f = (nama: string, s: string) => ({ nama, data: enc.encode(s) });
    const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n';
    const NS = "http://schemas.openxmlformats.org";
    return zip([
      f("[Content_Types].xml", `${XML}<Types xmlns="${NS}/package/2006/content-types">`
        + `<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>`
        + `<Default Extension="xml" ContentType="application/xml"/>`
        + `<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>`
        + `<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>`
        + h.map((_, i) => `<Override PartName="/xl/worksheets/sheet${i + 1}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>`).join("")
        + `</Types>`),
      f("_rels/.rels", `${XML}<Relationships xmlns="${NS}/package/2006/relationships">`
        + `<Relationship Id="rId1" Type="${NS}/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>`),
      f("xl/workbook.xml", `${XML}<workbook xmlns="${NS}/spreadsheetml/2006/main" xmlns:r="${NS}/officeDocument/2006/relationships"><sheets>`
        + h.map((s, i) => `<sheet name="${xml(s.nama)}" sheetId="${i + 1}" r:id="rId${i + 1}"/>`).join("")
        + `</sheets></workbook>`),
      f("xl/_rels/workbook.xml.rels", `${XML}<Relationships xmlns="${NS}/package/2006/relationships">`
        + h.map((_, i) => `<Relationship Id="rId${i + 1}" Type="${NS}/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet${i + 1}.xml"/>`).join("")
        + `<Relationship Id="rId${h.length + 1}" Type="${NS}/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>`),
      f("xl/styles.xml", `${XML}<styleSheet xmlns="${NS}/spreadsheetml/2006/main">`
        + `<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>`
        + `<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>`
        + `<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>`
        + `<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>`
        + `<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>`
        + `<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs></styleSheet>`),
      ...h.map((s, i) => f(`xl/worksheets/sheet${i + 1}.xml`, `${XML}<worksheet xmlns="${NS}/spreadsheetml/2006/main">`
        + `<sheetFormatPr defaultColWidth="20" defaultRowHeight="15"/>`
        + `<sheetData>${s.baris.map((r, j) => `<row r="${j + 1}">${r.map((v, k) => sel(v, `${lajur(k)}${j + 1}`, j === 0)).join("")}</row>`).join("")}</sheetData>`
        + `</worksheet>`)),
    ]);
  }

  respons(namaFail: string) {
    return new Response(this.bina(), {
      headers: {
        "content-type": "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
        "content-disposition": `attachment; filename="${namaFail.replace(/[^\x20-\x7e]|["\\]/g, "_")}"`,
        "cache-control": "no-store",
      },
    });
  }
}
