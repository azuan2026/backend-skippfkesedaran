/** Format masa (BM, waktu Malaysia UTC+8 tanpa DST) — setara App\Notifications\Masa & toIso8601String Laravel. */

import { kiniMs } from "./asas";

const BULAN = ["Jan", "Feb", "Mac", "Apr", "Mei", "Jun", "Jul", "Ogo", "Sep", "Okt", "Nov", "Dis"];
export const MYT_MS = 8 * 3600 * 1000;

/** Format API: `2027-01-15T01:00:00+00:00` (sama seperti Laravel). */
export function iso(t: string | Date | null | undefined): string | null {
  if (!t) return null;
  return new Date(t).toISOString().replace(/\.\d{3}Z$/, "+00:00");
}

/** Simpan: ISO UTC standard. Pulangkan null jika tidak sah. */
export function keUtc(s: unknown): string | null {
  if (typeof s !== "string" || s.trim() === "") return null;
  const d = new Date(s);
  return Number.isNaN(d.getTime()) ? null : d.toISOString();
}

/** Komponen tarikh/masa waktu Malaysia (guna getter UTC pada masa + 8 jam). */
const myt = (t: string | Date) => new Date(new Date(t).getTime() + MYT_MS);

export function tarikh(t: string | Date): string {
  const l = myt(t);
  return `${l.getUTCDate()} ${BULAN[l.getUTCMonth()]} ${l.getUTCFullYear()}`;
}

export function masa(t: string | Date): string {
  const l = myt(t);
  const j = l.getUTCHours();
  const g = j % 12 === 0 ? 12 : j % 12;
  return `${g}:${String(l.getUTCMinutes()).padStart(2, "0")}${j < 12 ? " pagi" : j < 19 ? " petang" : " malam"}`;
}

export function julat(mula: string | Date, tamat: string | Date): string {
  return hariMyt(mula) === hariMyt(tamat)
    ? `${tarikh(mula)}, ${masa(mula)} – ${masa(tamat)}`
    : `${tarikh(mula)} ${masa(mula)} – ${tarikh(tamat)} ${masa(tamat)}`;
}

/** Tarikh kalendar (YYYY-MM-DD) → "10 Dis 2026". */
export function hari(ymd: string): string {
  const [y, m, d] = ymd.split("-").map(Number);
  return `${d} ${BULAN[m! - 1]} ${y}`;
}

/** YYYY-MM-DD waktu Malaysia bagi masa t. */
export const hariMyt = (t: string | Date) => myt(t).toISOString().slice(0, 10);

/** Permulaan hari (00:00 MYT) bagi tarikh YYYY-MM-DD, sebagai Date UTC. */
export const mulaHariMyt = (ymd: string) => new Date(new Date(`${ymd}T00:00:00.000Z`).getTime() - MYT_MS);

/** Tambah hari pada YYYY-MM-DD. */
export function tambahHari(ymd: string, n: number): string {
  const d = new Date(`${ymd}T00:00:00.000Z`);
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
}

/** Beza hari kalendar (b − a) antara dua YYYY-MM-DD. */
export const bezaHari = (a: string, b: string) =>
  Math.round((Date.parse(`${b}T00:00:00Z`) - Date.parse(`${a}T00:00:00Z`)) / 86400000);

/** "Sekarang" sebagai Date yang getter UTC-nya memberi komponen waktu Malaysia. */
export const kiniMyt = () => new Date(kiniMs() + MYT_MS);

/** Tarikh hari ini (YYYY-MM-DD) waktu Malaysia. */
export const hariIniMyt = () => kiniMyt().toISOString().slice(0, 10);
