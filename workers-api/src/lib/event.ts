import { ada, type Pengguna } from "./jenis";
import { iso } from "./masa";

export const STATUS_EVENT = ["cadangan", "diluluskan", "ditolak", "selesai", "dibatalkan"] as const;
export type StatusEvent = (typeof STATUS_EVENT)[number];
/** Status yang boleh dilihat semua pegawai cawangan. */
export const STATUS_AWAM: StatusEvent[] = ["diluluskan", "selesai", "dibatalkan"];
/** Status yang mengisi jadual (untuk semakan pertindihan). */
export const STATUS_JADUAL: StatusEvent[] = ["cadangan", "diluluskan"];

export type BarisEvent = {
  id: string; cawangan_id: string; nama: string; jenis_event_id: number; mula: string; tamat: string;
  daerah_id: number; lokasi_id: number | null; tempat: string | null; penganjur: string | null;
  sasaran_peserta: number | null; barang_diperlukan: string | null; catatan: string | null;
  status: StatusEvent; sebab: string | null; pic_id: string; dicipta_oleh: string;
  disemak_oleh: string | null; disemak_pada: string | null; created_at: string; updated_at: string;
  je_nama: string | null; d_nama: string | null; l_nama: string | null;
  pic_name: string | null; pic_email: string | null; pic_status: string | null;
};

/** SELECT event + relasi senarai (jenis, daerah, lokasi, PIC). Alias jadual: `e`. */
export const PILIH_EVENT = `SELECT e.*, je.nama AS je_nama, d.nama AS d_nama, l.nama AS l_nama,
  p.name AS pic_name, p.email AS pic_email, p.status AS pic_status
  FROM events e
  LEFT JOIN jenis_event je ON je.id = e.jenis_event_id
  LEFT JOIN daerah d ON d.id = e.daerah_id
  LEFT JOIN lokasi l ON l.id = e.lokasi_id
  LEFT JOIN users p ON p.id = e.pic_id`;

export const cawanganDari = (u: Pengguna, env: Env) => u.cawangan_id ?? env.DEFAULT_CAWANGAN_ID ?? "cpf-pahang";
export const penyelaras = (u: Pengguna) => ada(u, "penyelaras", "superadmin");

const LIBAT = (k: string) =>
  `(e.pic_id = ${k} OR e.dicipta_oleh = ${k} OR EXISTS (SELECT 1 FROM event_pegawai ep WHERE ep.event_id = e.id AND ep.user_id = ${k}))`;

/** Syarat SQL "pengguna terlibat" (PIC, pencipta atau pegawai bertugas). Satu parameter: id pengguna. */
export const SQL_TERLIBAT = LIBAT("?1");

/** Syarat SQL event yang boleh dilihat (cawangan diikat oleh pemanggil). Pulangkan [sql, nilai]. */
export function syaratLihat(u: Pengguna): [string, unknown[]] {
  if (penyelaras(u)) return ["1=1", []];
  return [
    `(e.status IN ('diluluskan','selesai','dibatalkan') OR e.pic_id = ? OR e.dicipta_oleh = ?
      OR EXISTS (SELECT 1 FROM event_pegawai ep WHERE ep.event_id = e.id AND ep.user_id = ?))`,
    [u.id, u.id, u.id],
  ];
}

const orang = (id: string | null, name: string | null | undefined, email: string | null | undefined) =>
  id ? { id, name: name ?? null, email: email ?? null } : null;

export function eventKeApi(e: BarisEvent) {
  return {
    id: e.id,
    nama: e.nama,
    jenisEvent: e.je_nama === null ? null : { id: e.jenis_event_id, nama: e.je_nama },
    mula: iso(e.mula),
    tamat: iso(e.tamat),
    daerah: e.d_nama === null ? null : { id: e.daerah_id, nama: e.d_nama },
    lokasi: e.lokasi_id && e.l_nama !== null ? { id: e.lokasi_id, nama: e.l_nama } : null,
    tempat: e.tempat,
    status: e.status,
    pic: orang(e.pic_id, e.pic_name, e.pic_email),
  };
}

type Orang = { id: string; name: string; email: string };

export type ButiranEvent = {
  e: BarisEvent;
  pegawai: Orang[];
  pencipta: Orang | null;
  penyemak: Orang | null;
  laporan: { peserta_sebenar: number; ringkasan: string; isu: string | null; dihantar_oleh: string; created_at: string;
    h_name: string | null; h_email: string | null } | null;
};

export const terlibat = (b: ButiranEvent, u: Pengguna) =>
  u.id === b.e.dicipta_oleh || u.id === b.e.pic_id || b.pegawai.some((p) => p.id === u.id);

export const bolehLihat = (b: ButiranEvent, u: Pengguna) =>
  STATUS_AWAM.includes(b.e.status) || penyelaras(u) || terlibat(b, u);

export function bolehSunting(e: BarisEvent, u: Pengguna) {
  if (penyelaras(u)) return ["cadangan", "ditolak", "diluluskan"].includes(e.status);
  return e.dicipta_oleh === u.id && ["cadangan", "ditolak"].includes(e.status);
}
export const bolehSemak = (e: BarisEvent, u: Pengguna) => penyelaras(u) && e.status === "cadangan";
export function bolehBatal(e: BarisEvent, u: Pengguna) {
  if (penyelaras(u)) return ["cadangan", "diluluskan"].includes(e.status);
  return e.dicipta_oleh === u.id && e.status === "cadangan";
}
export const bolehLapor = (e: BarisEvent, u: Pengguna, kiniIso: string) =>
  e.status === "diluluskan" && e.tamat <= kiniIso && (e.pic_id === u.id || penyelaras(u));

export function butiranKeApi(b: ButiranEvent, u: Pengguna, kiniIso: string) {
  const { e, laporan } = b;
  return {
    ...eventKeApi(e),
    penganjur: e.penganjur,
    sasaranPeserta: e.sasaran_peserta,
    barangDiperlukan: e.barang_diperlukan,
    catatan: e.catatan,
    sebab: e.sebab,
    pegawai: b.pegawai,
    diciptaOleh: b.pencipta,
    disemakOleh: b.penyemak,
    disemakPada: iso(e.disemak_pada),
    createdAt: iso(e.created_at),
    laporan: laporan
      ? {
          pesertaSebenar: laporan.peserta_sebenar,
          ringkasan: laporan.ringkasan,
          isu: laporan.isu,
          dihantarOleh: orang(laporan.dihantar_oleh, laporan.h_name, laporan.h_email),
          dihantarPada: iso(laporan.created_at),
        }
      : null,
    kebenaran: {
      edit: bolehSunting(e, u),
      semak: bolehSemak(e, u),
      batal: bolehBatal(e, u),
      laporan: bolehLapor(e, u, kiniIso),
    },
  };
}

/** Muat event penuh (dalam cawangan). Pulang null jika tiada. */
export async function muatButiran(db: D1Database, id: string, cawangan: string): Promise<ButiranEvent | null> {
  const [ev, peg, lap] = await db.batch([
    db.prepare(`${PILIH_EVENT} WHERE e.id = ? AND e.cawangan_id = ?`).bind(id, cawangan),
    db.prepare(`SELECT u.id, u.name, u.email FROM event_pegawai ep JOIN users u ON u.id = ep.user_id
      WHERE ep.event_id = ? ORDER BY u.name COLLATE NOCASE`).bind(id),
    db.prepare(`SELECT l.*, h.name AS h_name, h.email AS h_email FROM event_laporan l
      LEFT JOIN users h ON h.id = l.dihantar_oleh WHERE l.event_id = ?`).bind(id),
  ]);
  const e = ev!.results[0] as BarisEvent | undefined;
  if (!e) return null;
  const ids = [e.dicipta_oleh, e.disemak_oleh].filter(Boolean) as string[];
  const org = ids.length
    ? (await db.prepare(`SELECT id, name, email FROM users WHERE id IN (${ids.map(() => "?").join(",")})`).bind(...ids).all<Orang>()).results
    : [];
  const cari = (x: string | null) => org.find((o) => o.id === x) ?? null;
  return {
    e,
    pegawai: peg!.results as Orang[],
    pencipta: cari(e.dicipta_oleh),
    penyemak: cari(e.disemak_oleh),
    laporan: (lap!.results[0] as ButiranEvent["laporan"]) ?? null,
  };
}

/** Event lain (cadangan/diluluskan) yang bertindih masa dengan mana-mana pegawai ini. */
export async function pertindihan(
  db: D1Database, cawangan: string, userIds: string[], mula: string, tamat: string, kecualiId: string | null = null,
) {
  const ids = [...new Set(userIds.filter(Boolean))];
  if (!ids.length) return [];
  const tanda = ids.map(() => "?").join(",");
  const r = await db.prepare(
    `SELECT e.id, e.nama, e.mula, e.tamat, e.status, e.pic_id FROM events e
     WHERE e.cawangan_id = ? AND e.status IN ('cadangan','diluluskan') ${kecualiId ? "AND e.id != ?" : ""}
       AND e.mula < ? AND e.tamat > ?
       AND (e.pic_id IN (${tanda}) OR EXISTS (SELECT 1 FROM event_pegawai ep WHERE ep.event_id = e.id AND ep.user_id IN (${tanda})))
     ORDER BY e.mula`,
  ).bind(cawangan, ...(kecualiId ? [kecualiId] : []), tamat, mula, ...ids, ...ids)
    .all<{ id: string; nama: string; mula: string; tamat: string; status: string; pic_id: string }>();
  if (!r.results.length) return [];

  const evIds = r.results.map((e) => e.id);
  const orang = await db.prepare(
    `SELECT ep.event_id, u.id, u.name FROM event_pegawai ep JOIN users u ON u.id = ep.user_id
     WHERE ep.event_id IN (${evIds.map(() => "?").join(",")})
     UNION ALL SELECT e.id, u.id, u.name FROM events e JOIN users u ON u.id = e.pic_id WHERE e.id IN (${evIds.map(() => "?").join(",")})`,
  ).bind(...evIds, ...evIds).all<{ event_id: string; id: string; name: string }>();

  const out: { pegawai: { id: string; name: string }; event: Record<string, unknown> }[] = [];
  for (const e of r.results) {
    // Susunan seperti Laravel: PIC dahulu, kemudian pegawai bertugas; unik ikut id.
    const semua = [
      ...orang.results.filter((o) => o.event_id === e.id && o.id === e.pic_id),
      ...orang.results.filter((o) => o.event_id === e.id && o.id !== e.pic_id),
    ];
    const dilihat = new Set<string>();
    for (const o of semua) {
      if (dilihat.has(o.id) || !ids.includes(o.id)) continue;
      dilihat.add(o.id);
      out.push({
        pegawai: { id: o.id, name: o.name },
        event: { id: e.id, nama: e.nama, mula: iso(e.mula), tamat: iso(e.tamat), status: e.status },
      });
    }
  }
  return out;
}
