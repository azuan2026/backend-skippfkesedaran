import { deleteCookie, getCookie, setCookie } from "hono/cookie";
import { createMiddleware } from "hono/factory";
import { epoch, samaSelamat, sekarang, sha256Hex, tokenRawak } from "./asas";
import { cariPengguna } from "./akses";
import { RalatHttp, ip } from "./http";
import { ada, type AppEnv, type Ctx, type Peranan } from "./jenis";

export const KUKI_SESI = "skippf_sesi";
export const KUKI_XSRF = "XSRF-TOKEN";
const SEGAR_SAAT = 300; // kemas kini last_activity paling kerap setiap 5 minit (jimat tulisan D1)

const hayatSaat = (env: Env) => Number(env.SESSION_LIFETIME_MIN || 480) * 60;
const selamat = (env: Env) => env.SESSION_SECURE_COOKIE !== "false";

function tetapKukiSesi(c: Ctx, token: string) {
  setCookie(c, KUKI_SESI, token, {
    path: "/", httpOnly: true, secure: selamat(c.env), sameSite: "Lax", maxAge: hayatSaat(c.env),
  });
}

/** Cookie XSRF (boleh dibaca JS) — sandaran CSRF untuk pelayar tanpa Sec-Fetch-Site. */
export function pastikanXsrf(c: Ctx) {
  if (getCookie(c, KUKI_XSRF)) return;
  setCookie(c, KUKI_XSRF, tokenRawak(24), { path: "/", secure: selamat(c.env), sameSite: "Lax", maxAge: hayatSaat(c.env) });
}

export async function mulaSesi(c: Ctx, userId: string): Promise<void> {
  const lama = getCookie(c, KUKI_SESI);
  const token = tokenRawak();
  const stmts = [
    c.env.DB.prepare("INSERT INTO sessions (id, user_id, ip, user_agent, created_at, last_activity) VALUES (?,?,?,?,?,?)")
      .bind(await sha256Hex(token), userId, ip(c), c.req.header("user-agent")?.slice(0, 500) ?? null, sekarang(), epoch()),
  ];
  // Jana semula sesi (elak session fixation): buang sesi lama dari pelayar ini.
  if (lama) stmts.push(c.env.DB.prepare("DELETE FROM sessions WHERE id = ?").bind(await sha256Hex(lama)));
  await c.env.DB.batch(stmts);
  tetapKukiSesi(c, token);
  deleteCookie(c, KUKI_XSRF, { path: "/" });
  setCookie(c, KUKI_XSRF, tokenRawak(24), { path: "/", secure: selamat(c.env), sameSite: "Lax", maxAge: hayatSaat(c.env) });
}

export async function tamatSesi(c: Ctx): Promise<void> {
  const token = getCookie(c, KUKI_SESI);
  if (token) await c.env.DB.prepare("DELETE FROM sessions WHERE id = ?").bind(await sha256Hex(token)).run();
  deleteCookie(c, KUKI_SESI, { path: "/" });
}

/** Muatkan pengguna dari cookie sesi (jika ada). Tidak menolak permintaan. */
export const muatSesi = createMiddleware<AppEnv>(async (c, next) => {
  c.set("pengguna", null);
  c.set("sesiId", null);
  const token = getCookie(c, KUKI_SESI);
  if (token) {
    const id = await sha256Hex(token);
    const s = await c.env.DB.prepare("SELECT user_id, last_activity FROM sessions WHERE id = ?")
      .bind(id).first<{ user_id: string; last_activity: number }>();
    const kini = epoch();
    if (s && s.last_activity >= kini - hayatSaat(c.env)) {
      const p = await cariPengguna(c.env.DB, "u.id = ?", s.user_id);
      if (p) {
        c.set("pengguna", p);
        c.set("sesiId", id);
        if (kini - s.last_activity > SEGAR_SAAT) {
          c.executionCtx.waitUntil(
            c.env.DB.prepare("UPDATE sessions SET last_activity = ? WHERE id = ?").bind(kini, id).run().then(() => undefined),
          );
          tetapKukiSesi(c, token);
        }
      }
    } else if (s) {
      await c.env.DB.prepare("DELETE FROM sessions WHERE id = ?").bind(id).run();
    }
  }
  await next();
});

const SELAMAT = ["GET", "HEAD", "OPTIONS"];

/**
 * Lindungan CSRF (setara preventRequestForgery Laravel): permintaan mengubah data diterima jika
 * Sec-Fetch-Site = same-origin, atau header X-XSRF-TOKEN sepadan cookie XSRF-TOKEN.
 */
export const csrf = (kecuali: string[] = []) =>
  createMiddleware<AppEnv>(async (c, next) => {
    if (!SELAMAT.includes(c.req.method) && !kecuali.includes(c.req.path)) {
      const site = c.req.header("sec-fetch-site");
      const kuki = getCookie(c, KUKI_XSRF);
      const header = c.req.header("x-xsrf-token");
      const ok = site === "same-origin" || (!!kuki && !!header && samaSelamat(kuki, header));
      if (!ok) throw new RalatHttp(419, { message: "CSRF token mismatch." });
    }
    await next();
  });

/** Wajib log masuk; status selain `aktif` ditolak kecuali `bolehTidakAktif`. */
export const wajibLogin = (bolehTidakAktif = false) =>
  createMiddleware<AppEnv>(async (c, next) => {
    const p = c.get("pengguna");
    if (!p) throw new RalatHttp(401, { error: "unauthenticated", message: "Sila log masuk." });
    if (!bolehTidakAktif && p.status !== "aktif") {
      throw new RalatHttp(403, { error: "inactive", status: p.status, message: "Akaun belum diaktifkan." });
    }
    await next();
  });

export const peranan = (...roles: Peranan[]) =>
  createMiddleware<AppEnv>(async (c, next) => {
    if (!ada(c.get("pengguna"), ...roles)) {
      throw new RalatHttp(403, { error: "forbidden", message: "Anda tiada kebenaran." });
    }
    await next();
  });

export const penggunaWajib = (c: Ctx) => c.get("pengguna")!;
