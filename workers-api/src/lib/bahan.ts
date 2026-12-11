import { ada, type Pengguna } from "./jenis";
import { iso } from "./masa";
import { MIME, type JenisBahan } from "./storan";

/** SELECT bahan + relasi senarai. Alias: `b`. (Endpoint penuh dalam Fasa C.) */
export const PILIH_BAHAN = `SELECT b.*, ev.nama AS ev_nama, d.nama AS d_nama, u.name AS u_name, u.email AS u_email,
  (SELECT json_group_array(json_object('id', k.id, 'nama', k.nama)) FROM
     (SELECT k.id, k.nama FROM bahan_kategori bk JOIN kategori_bahan k ON k.id = bk.kategori_bahan_id
      WHERE bk.bahan_id = b.id ORDER BY k.nama COLLATE NOCASE) k) AS kategori_json
  FROM bahan b
  LEFT JOIN events ev ON ev.id = b.event_id
  LEFT JOIN daerah d ON d.id = b.daerah_id
  LEFT JOIN users u ON u.id = b.dimuat_naik_oleh`;

export type BarisBahan = {
  id: string; tajuk: string; jenis: string; status: string; tarikh: string; event_id: string | null; daerah_id: number;
  nama_fail: string; mime: string; saiz: number; media_status: string; lebar: number | null; tinggi: number | null;
  durasi: number | null; thumbnail_key: string | null; bil_paparan: number; bil_muat_turun: number; created_at: string;
  dimuat_naik_oleh: string; ev_nama: string | null; d_nama: string | null; u_name: string | null; u_email: string | null;
  kategori_json: string;
};

/** Fail sudah lengkap dimuat naik (bukan draf). */
export const adaFail = (b: { status: string }) => b.status !== "draf";

export function bahanKeApi(b: BarisBahan) {
  return {
    id: b.id,
    tajuk: b.tajuk,
    jenis: b.jenis,
    status: b.status,
    tarikh: b.tarikh,
    event: b.event_id && b.ev_nama !== null ? { id: b.event_id, nama: b.ev_nama } : null,
    daerah: b.d_nama === null ? null : { id: b.daerah_id, nama: b.d_nama },
    kategori: JSON.parse(b.kategori_json || "[]"),
    fail: { nama: b.nama_fail, mime: b.mime, saiz: b.saiz },
    media: { status: b.media_status, lebar: b.lebar, tinggi: b.tinggi, durasi: b.durasi === null ? null : Number(b.durasi) },
    // Distrim terus dari R2 melalui Worker (same-origin; tiada URL presigned).
    thumbnailUrl: adaFail(b) && b.thumbnail_key ? `/api/bahan/${b.id}/thumbnail` : null,
    dimuatNaikOleh: { id: b.dimuat_naik_oleh, name: b.u_name, email: b.u_email },
    bilPaparan: b.bil_paparan,
    bilMuatTurun: b.bil_muat_turun,
    createdAt: iso(b.created_at),
  };
}

// ── Butiran & kebenaran (setara Bahan::canX / toApi($detail)) ───────────────


export type BarisBahanPenuh = BarisBahan & {
  cawangan_id: string; keterangan: string | null; lokasi_id: number | null; tempat: string | null;
  kebenaran_gambar: number | null; sebab: string | null; storage_key: string; upload_id: string | null;
  preview_key: string | null; disemak_oleh: string | null; disemak_pada: string | null; dihantar_pada: string | null;
  deleted_at: string | null;
};

export const penyelarasBahan = (u: Pengguna) => ada(u, "penyelaras", "superadmin");
export const pemilik = (b: { dimuat_naik_oleh: string }, u: Pengguna) => b.dimuat_naik_oleh === u.id;
export const bolehLihatBahan = (b: { status: string; dimuat_naik_oleh: string }, u: Pengguna) =>
  b.status === "diluluskan" || penyelarasBahan(u) || pemilik(b, u);
export const bolehSuntingBahan = (b: { status: string; dimuat_naik_oleh: string }, u: Pengguna) =>
  penyelarasBahan(u) || (pemilik(b, u) && b.status !== "diluluskan");
export const bolehSemakBahan = (b: { status: string }, u: Pengguna) => penyelarasBahan(u) && b.status === "menunggu";
export const bolehPadamBahan = bolehSuntingBahan;

/** Syarat SQL (alias `b`) bahan yang boleh dilihat; cawangan diikat pemanggil. */
export function syaratLihatBahan(u: Pengguna): [string, unknown[]] {
  return penyelarasBahan(u) ? ["1=1", []] : ["(b.status = 'diluluskan' OR b.dimuat_naik_oleh = ?)", [u.id]];
}

/** Nama fail semasa dimuat turun: tajuk + sambungan asal. */
export function namaMuatTurun(b: { tajuk: string; nama_fail: string; jenis: string; mime: string }) {
  const m = /\.([^./\\]+)$/.exec(b.nama_fail);
  const ext = (m?.[1] ?? MIME[b.jenis as JenisBahan]?.[b.mime] ?? "bin").toLowerCase();
  const asas = b.tajuk.replace(/[^\p{L}\p{N}\-_. ]+/gu, "").trim() || "bahan";
  return `${[...asas].slice(0, 120).join("")}.${ext}`;
}

type Orang = { id: string; name: string; email: string };

export async function muatBahan(db: D1Database, id: string, cawangan: string) {
  const [b, peg, extra] = await db.batch([
    db.prepare(`${PILIH_BAHAN} WHERE b.id = ? AND b.cawangan_id = ? AND b.deleted_at IS NULL`).bind(id, cawangan),
    db.prepare(`SELECT u.id, u.name, u.email FROM bahan_pegawai bp JOIN users u ON u.id = bp.user_id
      WHERE bp.bahan_id = ? ORDER BY u.name COLLATE NOCASE`).bind(id),
    db.prepare(`SELECT l.id AS l_id, l.nama AS l_nama, s.id AS s_id, s.name AS s_name, s.email AS s_email
      FROM bahan b LEFT JOIN lokasi l ON l.id = b.lokasi_id LEFT JOIN users s ON s.id = b.disemak_oleh WHERE b.id = ?`).bind(id),
  ]);
  const baris = b!.results[0] as BarisBahanPenuh | undefined;
  if (!baris) return null;
  const x = extra!.results[0] as { l_id: number | null; l_nama: string | null; s_id: string | null; s_name: string | null; s_email: string | null };
  return {
    b: baris,
    pegawai: peg!.results as Orang[],
    lokasi: x.l_id ? { id: x.l_id, nama: x.l_nama } : null,
    penyemak: x.s_id ? { id: x.s_id, name: x.s_name, email: x.s_email } : null,
  };
}

export type ButiranBahan = NonNullable<Awaited<ReturnType<typeof muatBahan>>>;

export function bahanButiranKeApi(d: ButiranBahan, u: Pengguna) {
  const { b } = d;
  const siap = adaFail(b);
  return {
    ...bahanKeApi(b),
    keterangan: b.keterangan,
    lokasi: d.lokasi,
    tempat: b.tempat,
    kebenaranGambar: b.kebenaran_gambar === null ? null : Boolean(b.kebenaran_gambar),
    sebab: b.sebab,
    pegawai: d.pegawai,
    disemakOleh: d.penyemak,
    disemakPada: iso(b.disemak_pada),
    dihantarPada: iso(b.dihantar_pada),
    // Fail untuk paparan dalam pelayar (distrim dari R2 melalui Worker; sokong Range).
    lihatUrl: siap ? `/api/bahan/${b.id}/fail` : null,
    kebenaran: {
      edit: bolehSuntingBahan(b, u),
      semak: bolehSemakBahan(b, u),
      padam: bolehPadamBahan(b, u),
      muatTurun: siap && bolehLihatBahan(b, u),
    },
  };
}

export function rekodAkses(db: D1Database, bahanId: string, userId: string, jenis: "paparan" | "muat_turun" | "zip", kini: string) {
  const lajur = jenis === "paparan" ? "bil_paparan" : jenis === "muat_turun" ? "bil_muat_turun" : null;
  return [
    ...(lajur ? [db.prepare(`UPDATE bahan SET ${lajur} = ${lajur} + 1 WHERE id = ?`).bind(bahanId)] : []),
    db.prepare("INSERT INTO bahan_akses (bahan_id, user_id, jenis, created_at) VALUES (?,?,?,?)").bind(bahanId, userId, jenis, kini),
  ];
}
