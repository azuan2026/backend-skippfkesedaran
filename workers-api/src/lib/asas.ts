/** Utiliti kecil: masa, ULID, rawak, hash. */

let masaTetap: number | null = null;

/** Untuk ujian sahaja: tetapkan "sekarang" (setara Carbon::setTestNow). `null` = masa sebenar. */
export function tetapMasa(t: Date | string | null) {
  masaTetap = t === null ? null : new Date(t).getTime();
}

export const kiniMs = () => masaTetap ?? Date.now();
export const kini = () => new Date(kiniMs());
export const sekarang = () => kini().toISOString();
export const epoch = () => Math.floor(kiniMs() / 1000);

const CROCKFORD = "0123456789abcdefghjkmnpqrstvwxyz"; // huruf kecil, sama seperti Str::ulid() Laravel

/** ULID (26 aksara, boleh disusun ikut masa) — sama format dengan id pengguna Laravel. */
export function ulid(ms = Date.now()): string {
  let masa = "";
  for (let i = 0, t = ms; i < 10; i++, t = Math.floor(t / 32)) masa = CROCKFORD[t % 32] + masa;
  const rawak = crypto.getRandomValues(new Uint8Array(16));
  let ekor = "";
  for (let i = 0; i < 16; i++) ekor += CROCKFORD[rawak[i]! % 32];
  return masa + ekor;
}

export function tokenRawak(bait = 32): string {
  const b = crypto.getRandomValues(new Uint8Array(bait));
  return btoa(String.fromCharCode(...b)).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

export async function sha256Hex(teks: string): Promise<string> {
  const h = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(teks));
  return [...new Uint8Array(h)].map((x) => x.toString(16).padStart(2, "0")).join("");
}

/** Perbandingan rentetan masa-tetap (untuk token). */
export function samaSelamat(a: string, b: string): boolean {
  if (a.length !== b.length) return false;
  let beza = 0;
  for (let i = 0; i < a.length; i++) beza |= a.charCodeAt(i) ^ b.charCodeAt(i);
  return beza === 0;
}

/** Seperti middleware Laravel TrimStrings + ConvertEmptyStringsToNull. */
export function bersihkan<T>(v: T): T {
  if (typeof v === "string") {
    const t = v.trim();
    return (t === "" ? null : t) as T;
  }
  if (Array.isArray(v)) return v.map(bersihkan) as T;
  if (v && typeof v === "object") {
    return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, bersihkan(x)])) as T;
  }
  return v;
}
