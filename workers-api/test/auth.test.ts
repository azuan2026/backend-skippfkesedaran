import { describe, expect, it } from "vitest";
import { Klien, buatPengguna, db, googlePalsu, kiraAudit } from "./bantu";
import type { ProfilGoogle } from "../src/lib/google";

const GMAIL = { ALLOWED_EMAIL_DOMAINS: "moh.gov.my,gmail.com" };

/** Aliran Google penuh: redirect (dapat state cookie) → callback dengan profil palsu. */
async function loginGoogle(k: Klien, profil: Partial<ProfilGoogle> & { email: string }, env?: Partial<Env>) {
  googlePalsu.profil = { sub: "123", name: "Ali", email_verified: true, ...profil };
  const r = await k.get("/api/auth/google/redirect", { env });
  const state = new URL(r.headers.get("location")!).searchParams.get("state");
  return k.get(`/api/auth/google/callback?code=x&state=${state}`, { env });
}

describe("login dev", () => {
  it.each(["orang@gmail.com", "orang@moh.gov.my.evil.com"])("menolak emel bukan moh.gov.my: %s", async (email) => {
    const k = new Klien();
    const r = await k.post("/api/auth/dev-login", { email });
    expect(r.status).toBe(403);
    expect(r.body.error).toBe("domain_not_allowed");
    expect(await db().prepare("SELECT 1 FROM users WHERE email = ?").bind(email).first()).toBeNull();
    expect((await k.get("/api/me")).status).toBe(401);
  });

  it("pengguna baharu → menunggu, tiada peranan, cawangan lalai", async () => {
    const k = new Klien();
    expect((await k.post("/api/auth/dev-login", { email: "baharu@moh.gov.my" })).status).toBe(200);
    const me = await k.get("/api/me");
    expect(me.status).toBe(200);
    expect(me.body.user.status).toBe("menunggu");
    expect(me.body.roles).toEqual([]);
    expect(me.body.user.cawangan.id).toBe("cpf-pahang");
    const ref = await k.get("/api/ref/daerah");
    expect(ref.status).toBe(403);
    expect(ref.body.error).toBe("inactive");
    expect(await kiraAudit("pengguna.daftar")).toBe(1);
  });

  it("emel dalam SUPERADMIN_EMAILS → aktif sebagai superadmin (sekali sahaja)", async () => {
    const k = new Klien();
    await k.sebagai("boss@moh.gov.my");
    const me = await k.get("/api/me");
    expect(me.body.user.status).toBe("aktif");
    expect(me.body.roles).toEqual(["superadmin", "pegawai"]);
    expect((await k.post("/api/auth/logout")).status).toBe(200);
    await k.sebagai("boss@moh.gov.my");
    const n = await db().prepare("SELECT COUNT(*) n FROM user_roles r JOIN users u ON u.id = r.user_id WHERE u.email = ?")
      .bind("boss@moh.gov.my").first<{ n: number }>();
    expect(n!.n).toBe(2);
  });

  it("pengguna dinyahaktif tidak boleh login", async () => {
    await buatPengguna({ email: "keluar@moh.gov.my", status: "nyahaktif" });
    const k = new Klien();
    const r = await k.post("/api/auth/dev-login", { email: "keluar@moh.gov.my" });
    expect(r.status).toBe(403);
    expect(r.body.error).toBe("akaun_nyahaktif");
    expect((await k.get("/api/me")).status).toBe(401);
  });

  it("login & logout direkod dalam audit log; sesi tamat selepas logout", async () => {
    const k = new Klien();
    await k.sebagai("a@moh.gov.my");
    await k.post("/api/auth/logout");
    expect(await kiraAudit("auth.login")).toBe(1);
    expect(await kiraAudit("auth.logout")).toBe(1);
    expect((await k.get("/api/me")).status).toBe(401);
  });

  it("404 bila DEV_LOGIN dimatikan, dan sentiasa dimatikan dalam production", async () => {
    for (const env of [{ DEV_LOGIN: "false" }, { DEV_LOGIN: "true", APP_ENV: "production" }]) {
      const r = await new Klien().post("/api/auth/dev-login", { email: "a@moh.gov.my" }, { env });
      expect(r.status).toBe(404);
    }
    expect((await db().prepare("SELECT COUNT(*) n FROM users").first<{ n: number }>())!.n).toBe(0);
  });
});

describe("login Google", () => {
  it("redirect ke Google dengan hd=moh.gov.my & state", async () => {
    const r = await new Klien().get("/api/auth/google/redirect");
    expect(r.status).toBe(302);
    const loc = r.headers.get("location")!;
    expect(loc).toContain("accounts.google.com");
    expect(loc).toContain("hd=moh.gov.my");
    expect(loc).toContain(encodeURIComponent("http://localhost:3000/api/auth/google/callback"));
  });

  it("tanpa konfigurasi Google → kembali ke login dengan ralat", async () => {
    const r = await new Klien().get("/api/auth/google/redirect", { env: { GOOGLE_CLIENT_ID: "" } });
    expect(r.headers.get("location")).toBe("http://localhost:3000/login?error=google_tidak_dikonfigurasi");
  });

  it("callback sah → daftar pengguna & ke /menunggu", async () => {
    const k = new Klien();
    const r = await loginGoogle(k, { email: "ali@moh.gov.my", hd: "moh.gov.my", sub: "g-1" });
    expect(r.headers.get("location")).toBe("http://localhost:3000/menunggu");
    const u = await db().prepare("SELECT google_id, status FROM users WHERE email = ?").bind("ali@moh.gov.my").first();
    expect(u).toMatchObject({ google_id: "g-1", status: "menunggu" });
    expect((await k.get("/api/me")).body.user.email).toBe("ali@moh.gov.my");
  });

  it("callback tanpa state yang sepadan ditolak (CSRF login)", async () => {
    googlePalsu.profil = { sub: "1", email: "ali@moh.gov.my", hd: "moh.gov.my", email_verified: true };
    const r = await new Klien().get("/api/auth/google/callback?code=x&state=palsu");
    expect(r.headers.get("location")).toBe("http://localhost:3000/login?error=google_gagal");
  });

  it("callback tanpa claim hd yang betul ditolak walaupun emel nampak sah", async () => {
    const k = new Klien();
    const r = await loginGoogle(k, { email: "ali@moh.gov.my", hd: "lain.com" });
    expect(r.headers.get("location")).toBe("http://localhost:3000/login?error=domain_not_allowed");
    expect((await k.get("/api/me")).status).toBe(401);
  });

  it("callback akaun Gmail peribadi (tiada hd) ditolak", async () => {
    const r = await loginGoogle(new Klien(), { email: "ali@gmail.com" });
    expect(r.headers.get("location")).toBe("http://localhost:3000/login?error=domain_not_allowed");
  });

  it("pengguna Google menolak kebenaran → access_denied", async () => {
    const r = await new Klien().get("/api/auth/google/callback?error=access_denied");
    expect(r.headers.get("location")).toBe("http://localhost:3000/login?error=access_denied");
  });

  describe("bila gmail.com turut dibenarkan", () => {
    it("redirect tanpa hd", async () => {
      const r = await new Klien().get("/api/auth/google/redirect", { env: GMAIL });
      expect(r.headers.get("location")).not.toContain("hd=");
    });
    it("akaun Gmail disahkan → daftar & menunggu (emel huruf kecil)", async () => {
      const r = await loginGoogle(new Klien(), { email: "Ali@Gmail.com" }, GMAIL);
      expect(r.headers.get("location")).toBe("http://localhost:3000/menunggu");
      expect(await db().prepare("SELECT status FROM users WHERE email = 'ali@gmail.com'").first()).toEqual({ status: "menunggu" });
    });
    it("akaun Gmail belum disahkan ditolak", async () => {
      const r = await loginGoogle(new Klien(), { email: "ali@gmail.com", email_verified: false }, GMAIL);
      expect(r.headers.get("location")).toBe("http://localhost:3000/login?error=domain_not_allowed");
    });
    it("emel moh.gov.my masih wajib ada claim hd", async () => {
      const r = await loginGoogle(new Klien(), { email: "ali@moh.gov.my" }, GMAIL);
      expect(r.headers.get("location")).toBe("http://localhost:3000/login?error=domain_not_allowed");
    });
    it("domain lain tetap ditolak", async () => {
      const r = await loginGoogle(new Klien(), { email: "ali@yahoo.com" }, GMAIL);
      expect(r.headers.get("location")).toBe("http://localhost:3000/login?error=domain_not_allowed");
    });
    it("options memaparkan senarai domain", async () => {
      const r = await new Klien().get("/api/auth/options", { env: GMAIL });
      expect(r.body).toEqual({ domains: ["moh.gov.my", "gmail.com"], google: true });
    });
  });

  it("pengguna aktif → ke /dashboard", async () => {
    await buatPengguna({ email: "aktif@moh.gov.my", roles: ["pegawai"] });
    const r = await loginGoogle(new Klien(), { email: "aktif@moh.gov.my", hd: "moh.gov.my" });
    expect(r.headers.get("location")).toBe("http://localhost:3000/dashboard");
  });
});

describe("sesi & CSRF", () => {
  it("POST tanpa Sec-Fetch-Site dan tanpa token XSRF → 419", async () => {
    const k = new Klien();
    await k.sebagai("boss@moh.gov.my");
    const r = await k.post("/api/ref/daerah", { nama: "X" }, { headers: { "sec-fetch-site": "cross-site" } });
    expect(r.status).toBe(419);
  });

  it("token XSRF yang sepadan diterima sebagai sandaran", async () => {
    const k = new Klien();
    await k.sebagai("boss@moh.gov.my");
    await k.get("/api/auth/csrf-cookie");
    const token = k.kuki.get("XSRF-TOKEN")!;
    const r = await k.post("/api/ref/daerah", { nama: "Daerah Baru" }, {
      headers: { "sec-fetch-site": "", "x-xsrf-token": token },
    });
    expect(r.status).toBe(201);
  });

  it("cookie sesi HttpOnly; token disimpan sebagai hash sahaja", async () => {
    const k = new Klien();
    const r = await k.req("POST", "/api/auth/dev-login", { json: { email: "boss@moh.gov.my" } });
    const kuki = r.headers.getSetCookie().find((c) => c.startsWith("skippf_sesi="))!;
    expect(kuki).toMatch(/HttpOnly/i);
    expect(kuki).toMatch(/SameSite=Lax/i);
    const token = k.kuki.get("skippf_sesi")!;
    expect(await db().prepare("SELECT 1 FROM sessions WHERE id = ?").bind(token).first()).toBeNull();
  });

  it("sesi tamat selepas tempoh tidak aktif", async () => {
    const k = new Klien();
    await k.sebagai("boss@moh.gov.my");
    await db().prepare("UPDATE sessions SET last_activity = last_activity - 481 * 60").run();
    expect((await k.get("/api/me")).status).toBe(401);
  });

  it("login semula menggantikan sesi lama (tiada session fixation)", async () => {
    const k = new Klien();
    await k.sebagai("boss@moh.gov.my");
    const lama = k.kuki.get("skippf_sesi");
    await k.sebagai("boss@moh.gov.my");
    expect(k.kuki.get("skippf_sesi")).not.toBe(lama);
    expect((await db().prepare("SELECT COUNT(*) n FROM sessions").first<{ n: number }>())!.n).toBe(1);
  });
});
