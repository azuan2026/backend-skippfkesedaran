import { iso } from "./masa";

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
