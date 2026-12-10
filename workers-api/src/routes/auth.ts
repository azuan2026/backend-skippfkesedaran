import { Hono } from "hono";
import { deleteCookie, getCookie, setCookie } from "hono/cookie";
import { z } from "zod";
import {
  devLoginAktif, domainEmel, domainPengguna, emelDibenarkan, LoginDitolak, selesaikanPengguna, senaraiDomain,
} from "../lib/akses";
import { samaSelamat, tokenRawak } from "../lib/asas";
import { audit } from "../lib/audit";
import type { KlienGoogle } from "../lib/google";
import { RalatHttp, badanJson, ip, sahkan, tidakJumpa } from "../lib/http";
import type { AppEnv, Ctx } from "../lib/jenis";
import { mulaSesi, pastikanXsrf, tamatSesi } from "../lib/sesi";

const KUKI_STATE = "skippf_oauth";

const keFrontend = (c: Ctx, path: string) => c.redirect(`${String(c.env.FRONTEND_URL).replace(/\/$/, "")}${path}`, 302);
const uriPanggilBalik = (c: Ctx) => `${String(c.env.FRONTEND_URL).replace(/\/$/, "")}/api/auth/google/callback`;

export function laluanAuth(google: KlienGoogle) {
  const r = new Hono<AppEnv>();

  /** Mulakan login Google. `hd` mengehadkan pemilih akaun kepada domain Workspace (bila satu domain sahaja). */
  r.get("/google/redirect", (c) => {
    if (!c.env.GOOGLE_CLIENT_ID) return keFrontend(c, "/login?error=google_tidak_dikonfigurasi");
    const state = tokenRawak(24);
    setCookie(c, KUKI_STATE, state, {
      path: "/api/auth", httpOnly: true, secure: c.env.SESSION_SECURE_COOKIE !== "false", sameSite: "Lax", maxAge: 600,
    });
    const domains = senaraiDomain(c.env);
    const extra: Record<string, string> = { prompt: "select_account" };
    if (domains.length === 1 && !domainPengguna(domains[0]!)) extra.hd = domains[0]!;
    return c.redirect(google.urlLogin(c.env, state, uriPanggilBalik(c), extra), 302);
  });

  r.get("/google/callback", async (c) => {
    if (c.req.query("error")) return keFrontend(c, "/login?error=access_denied");
    const state = getCookie(c, KUKI_STATE);
    deleteCookie(c, KUKI_STATE, { path: "/api/auth" });
    const kod = c.req.query("code");
    if (!kod || !state || !samaSelamat(state, c.req.query("state") ?? "")) return keFrontend(c, "/login?error=google_gagal");

    let g;
    try {
      g = await google.profil(c.env, kod, uriPanggilBalik(c));
    } catch (e) {
      console.error("google callback", e);
      return keFrontend(c, "/login?error=google_gagal");
    }

    // Lapisan 1: emel disahkan Google, domain dibenarkan, dan untuk domain Workspace claim `hd` mesti sepadan.
    const domain = domainEmel(g.email);
    const hdOk = domain !== null && (domainPengguna(domain) ? g.hd === undefined : g.hd === domain);
    if (!g.email_verified || !emelDibenarkan(g.email, senaraiDomain(c.env)) || !hdOk) {
      await audit(c.env.DB, null, "auth.ditolak", "session", null, { email: g.email, sebab: "domain_not_allowed" }, ip(c));
      return keFrontend(c, "/login?error=domain_not_allowed");
    }

    let p;
    try {
      // Lapisan 2: semakan emel di server.
      p = await selesaikanPengguna(c.env, g.email, { name: g.name, avatar: g.picture, google_id: g.sub });
    } catch (e) {
      if (!(e instanceof LoginDitolak)) throw e;
      await audit(c.env.DB, null, "auth.ditolak", "session", null, { email: g.email, sebab: e.sebab }, ip(c));
      return keFrontend(c, `/login?error=${e.sebab}`);
    }

    await mulaSesi(c, p.id);
    await audit(c.env.DB, p.id, "auth.login", "session", null, null, ip(c));
    return keFrontend(c, p.status === "aktif" ? "/dashboard" : "/menunggu");
  });

  /** Login dev tanpa Google. 404 kecuali DEV_LOGIN=true & bukan production. */
  r.post("/dev-login", async (c) => {
    if (!devLoginAktif(c.env)) throw tidakJumpa();
    const data = sahkan(
      z.object({
        email: z.email({ error: "Emel tidak sah." }),
        name: z.string().max(200).nullish(),
      }),
      await badanJson(c),
    );
    let p;
    try {
      p = await selesaikanPengguna(c.env, data.email, { name: data.name });
    } catch (e) {
      if (e instanceof LoginDitolak) throw new RalatHttp(403, { error: e.sebab, message: e.message });
      throw e;
    }
    await mulaSesi(c, p.id);
    await audit(c.env.DB, p.id, "auth.login", "session", null, null, ip(c));
    return c.json({ ok: true, status: p.status });
  });

  r.post("/logout", async (c) => {
    const p = c.get("pengguna");
    if (p) await audit(c.env.DB, p.id, "auth.logout", "session");
    await tamatSesi(c);
    return c.json({ ok: true });
  });

  r.get("/options", (c) => c.json({ domains: senaraiDomain(c.env), google: !!c.env.GOOGLE_CLIENT_ID }));

  r.get("/csrf-cookie", (c) => {
    pastikanXsrf(c);
    return c.body(null, 204);
  });

  return r;
}
