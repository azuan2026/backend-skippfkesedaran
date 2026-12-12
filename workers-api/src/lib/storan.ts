/** Tetapan fail bahan, semakan kandungan, kuota storan & hidangan fail dari R2 (setara config/bahan.php, KuotaStoran). */

const MB = 1024 * 1024;

export const JENIS_BAHAN = ["poster", "gambar", "video", "dokumen"] as const;
export type JenisBahan = (typeof JENIS_BAHAN)[number];

/** MIME dibenarkan ikut jenis → sambungan fail. */
export const MIME: Record<JenisBahan, Record<string, string>> = {
  poster: { "image/jpeg": "jpg", "image/png": "png", "image/webp": "webp", "application/pdf": "pdf" },
  gambar: { "image/jpeg": "jpg", "image/png": "png", "image/webp": "webp", "image/heic": "heic", "image/heif": "heif" },
  video: { "video/mp4": "mp4", "video/quicktime": "mov", "video/webm": "webm", "video/x-matroska": "mkv", "video/3gpp": "3gp" },
  dokumen: { "application/pdf": "pdf" },
};

const num = (v: unknown, lalai: number) => {
  const n = Number(v);
  return v === undefined || v === null || v === "" || !Number.isFinite(n) ? lalai : n;
};

export function hadSaiz(env: Env, jenis: JenisBahan): number {
  const e = env as unknown as Record<string, string | undefined>;
  const lalai = { poster: 25, gambar: 25, video: 2048, dokumen: 50 }[jenis];
  return Math.round(num(e[`BAHAN_HAD_${jenis.toUpperCase()}_MB`], lalai) * MB);
}

/** Saiz setiap bahagian multipart (R2: semua bahagian kecuali terakhir sama saiz, min 5 MiB). */
export const saizBahagian = (env: Env) => Math.round(num(env.BAHAN_SAIZ_BAHAGIAN_MB, 16) * MB);
export const multipart = (env: Env, saiz: number) => saiz > saizBahagian(env);
export const bilBahagian = (env: Env, saiz: number) => Math.max(1, Math.ceil(saiz / saizBahagian(env)));

/** Saiz jangkaan bahagian n (bermula 1). */
export function saizBahagianKe(env: Env, saiz: number, n: number) {
  const p = saizBahagian(env);
  return Math.max(0, Math.min(p, saiz - (n - 1) * p));
}

// ── Semak kandungan sebenar (magic bytes) ───────────────────────────────────

const ascii = (b: Uint8Array, a: number, n: number) => String.fromCharCode(...b.subarray(a, a + n));

/** Kenal pasti MIME dari bait pertama fail. */
export function sniff(b: Uint8Array): string {
  if (b[0] === 0xff && b[1] === 0xd8 && b[2] === 0xff) return "image/jpeg";
  if (ascii(b, 0, 8) === "\x89PNG\r\n\x1a\n") return "image/png";
  if (ascii(b, 0, 4) === "RIFF" && ascii(b, 8, 4) === "WEBP") return "image/webp";
  if (ascii(b, 0, 4) === "GIF8") return "image/gif";
  if (ascii(b, 0, 5) === "%PDF-") return "application/pdf";
  if (b[0] === 0x1a && b[1] === 0x45 && b[2] === 0xdf && b[3] === 0xa3) {
    return ascii(b, 0, 64).includes("webm") ? "video/webm" : "video/x-matroska";
  }
  if (ascii(b, 4, 4) === "ftyp") {
    const brand = ascii(b, 8, 4);
    if (["heic", "heix", "hevc", "heim", "heis", "mif1", "msf1"].includes(brand)) return "image/heic";
    if (brand === "avif" || brand === "avis") return "image/avif";
    if (brand === "qt  ") return "video/quicktime";
    if (brand.startsWith("3g")) return "video/3gpp";
    return "video/mp4";
  }
  // Bekas QuickTime lama tanpa ftyp
  if (["moov", "mdat", "wide", "free", "skip"].includes(ascii(b, 4, 4))) return "video/quicktime";
  return "application/octet-stream";
}

const keluarga = (m: string) =>
  m.startsWith("image/") ? "image" : m.startsWith("video/") || m === "application/mp4" ? "video" : m === "application/pdf" ? "pdf" : m;

export function mimeSepadan(jenis: JenisBahan, diisytihar: string, sebenar: string): boolean {
  if (keluarga(diisytihar) !== keluarga(sebenar)) return false;
  // Gambar mesti format raster dibenarkan (tolak SVG/HTML/GIF yang menyamar).
  if (keluarga(sebenar) === "image") return MIME[jenis][sebenar] !== undefined || ["image/heif", "image/avif"].includes(sebenar);
  // Bekas video sering dikesan sebagai satu sama lain; cukup keluarga sama.
  return true;
}

// ── Kuota storan (had percuma R2 10 GB seluruh akaun) ───────────────────────

export const hadKuota = (env: Env) => Math.round(num(env.STORAN_KUOTA_GB, 0) * 1024 ** 3);

/** Bait dalam bucket (dijejak dalam D1; bahan, gambar inventori, templat, slide, logo & backup D1 — termasuk yang dipadam lembut kerana failnya kekal). */
export async function gunaStoran(db: D1Database) {
  const r = await db.prepare(
    `SELECT COALESCE(SUM(CASE WHEN status != 'draf' THEN saiz + COALESCE(thumbnail_saiz, 0) END), 0)
              + (SELECT COALESCE(SUM(gambar_saiz), 0) FROM inventori_item)
              + (SELECT COALESCE(SUM(saiz), 0) FROM templat_versi)
              + (SELECT COALESCE(SUM(saiz), 0) FROM slide_jobs WHERE output_key IS NOT NULL)
              + (SELECT COALESCE(SUM(logo_saiz), 0) FROM slide_tema)
              + (SELECT COALESCE(SUM(saiz), 0) FROM backup_log WHERE status = 'siap') AS guna,
            COALESCE(SUM(CASE WHEN status = 'draf' THEN saiz END), 0) AS tempahan FROM bahan`,
  ).first<{ guna: number; tempahan: number }>();
  return { guna: r!.guna, tempahan: r!.tempahan };
}

const gb = (b: number) => `${(b / 1024 ** 3).toFixed(2)} GB`;

/** Mesej ralat jika fail tidak muat, atau null. */
export async function semakKuota(env: Env, saiz: number): Promise<string | null> {
  const had = hadKuota(env);
  if (had <= 0) return null;
  const { guna, tempahan } = await gunaStoran(env.DB);
  if (guna + tempahan + saiz <= had) return null;
  return `Storan platform hampir penuh (${gb(guna + tempahan)} daripada ${gb(had)} digunakan). Fail ini tidak dapat dimuat naik. Hubungi superadmin untuk kosongkan ruang.`;
}

export async function ringkasanStoran(env: Env) {
  const { guna, tempahan } = await gunaStoran(env.DB);
  const had = hadKuota(env);
  return { guna, tempahan, had, peratus: had > 0 ? Math.round(((guna + tempahan) / had) * 1000) / 10 : null };
}

// ── Hidang fail dari R2 (sokong Range untuk video & If-None-Match) ──────────

/** `filename*` UTF-8 + sandaran ASCII untuk Content-Disposition. */
export function disposisi(jenis: "inline" | "attachment", nama: string) {
  const ascii = nama.replace(/[^\x20-\x7e]/g, "_").replace(/["\\]/g, "_");
  return `${jenis}; filename="${ascii}"; filename*=UTF-8''${encodeURIComponent(nama)}`;
}

export async function hidangFail(
  req: Request, bucket: R2Bucket, key: string, o: { mime: string; nama?: string; muatTurun?: boolean; cache?: string },
): Promise<Response> {
  let obj: R2Object | R2ObjectBody | null;
  try {
    obj = await bucket.get(key, { range: req.headers, onlyIf: req.headers });
  } catch {
    const ada = await bucket.head(key);
    return new Response(null, { status: ada ? 416 : 404, headers: ada ? { "content-range": `bytes */${ada.size}` } : {} });
  }
  if (!obj) return Response.json({ error: "not_found", message: "Fail tidak dijumpai." }, { status: 404 });

  const h = new Headers({
    "content-type": o.mime,
    etag: obj.httpEtag,
    "accept-ranges": "bytes",
    "cache-control": o.cache ?? "private, max-age=3600",
    "x-content-type-options": "nosniff",
  });
  if (o.nama) h.set("content-disposition", disposisi(o.muatTurun ? "attachment" : "inline", o.nama));
  if (!("body" in obj)) return new Response(null, { status: 304, headers: h });

  const r = obj.range as { offset?: number; length?: number; suffix?: number } | undefined;
  if (r && req.headers.has("range")) {
    const mula = r.suffix !== undefined ? obj.size - r.suffix : (r.offset ?? 0);
    const panjang = r.suffix !== undefined ? r.suffix : (r.length ?? obj.size - mula);
    h.set("content-range", `bytes ${mula}-${mula + panjang - 1}/${obj.size}`);
    h.set("content-length", String(panjang));
    return new Response(obj.body, { status: 206, headers: h });
  }
  h.set("content-length", String(obj.size));
  return new Response(obj.body, { status: 200, headers: h });
}
