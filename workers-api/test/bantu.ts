import { createExecutionContext, waitOnExecutionContext } from "cloudflare:test";
import { env } from "cloudflare:workers";
import { buatApp } from "../src/app";
import { ulid } from "../src/lib/asas";
import type { ProfilGoogle } from "../src/lib/google";
import { googleSebenar } from "../src/lib/google";
import type { Peranan } from "../src/lib/jenis";

export const db = () => env.DB;

/** Profil Google palsu untuk panggilan seterusnya. */
export const googlePalsu = { profil: null as ProfilGoogle | null };

export const app = buatApp({
  google: {
    urlLogin: googleSebenar.urlLogin,
    async profil() {
      if (!googlePalsu.profil) throw new Error("tiada profil palsu");
      return googlePalsu.profil;
    },
  },
});

type Pilihan = { json?: unknown; headers?: Record<string, string>; env?: Partial<Env> };

/** Klien ujian dengan balang cookie (seperti pelayar). Permintaan dianggap same-origin secara lalai. */
export class Klien {
  kuki = new Map<string, string>();

  async req(method: string, path: string, p: Pilihan = {}) {
    const headers = new Headers({ accept: "application/json", "sec-fetch-site": "same-origin", ...p.headers });
    if (p.json !== undefined) headers.set("content-type", "application/json");
    if (this.kuki.size) headers.set("cookie", [...this.kuki].map(([k, v]) => `${k}=${v}`).join("; "));
    const ctx = createExecutionContext();
    const res = await app.request(
      path,
      { method, headers, body: p.json === undefined ? undefined : JSON.stringify(p.json), redirect: "manual" },
      { ...env, ...p.env },
      ctx,
    );
    await waitOnExecutionContext(ctx);
    for (const c of res.headers.getSetCookie()) {
      const [pasangan, ...atribut] = c.split(";");
      const [k, ...v] = pasangan!.split("=");
      const nilai = v.join("=");
      const tamat = atribut.some((a) => /max-age=0/i.test(a.trim()) || /expires=thu, 01 jan 1970/i.test(a.trim()));
      if (tamat || nilai === "") this.kuki.delete(k!.trim());
      else this.kuki.set(k!.trim(), nilai);
    }
    const teks = await res.text();
    let body: any = null;
    try {
      body = teks ? JSON.parse(teks) : null;
    } catch {
      body = teks;
    }
    return { status: res.status, body, headers: res.headers };
  }
  get = (path: string, p?: Pilihan) => this.req("GET", path, p);
  post = (path: string, json?: unknown, p?: Pilihan) => this.req("POST", path, { ...p, json: json ?? {} });
  patch = (path: string, json?: unknown, p?: Pilihan) => this.req("PATCH", path, { ...p, json: json ?? {} });

  /** Log masuk sebagai pengguna sedia ada (melalui login dev). */
  async sebagai(email: string) {
    const r = await this.post("/api/auth/dev-login", { email });
    if (r.status !== 200) throw new Error(`login ${email}: ${r.status} ${JSON.stringify(r.body)}`);
    return this;
  }
}

/** Cipta pengguna terus dalam DB (setara factory Laravel). */
export async function buatPengguna(o: { email?: string; name?: string; status?: string; roles?: Peranan[] } = {}) {
  const id = ulid();
  const email = o.email ?? `u${id.slice(-8).toLowerCase()}@moh.gov.my`;
  await env.DB.prepare("INSERT INTO users (id, name, email, status, cawangan_id) VALUES (?,?,?,?,?)")
    .bind(id, o.name ?? "Pegawai Ujian", email, o.status ?? "aktif", "cpf-pahang").run();
  for (const r of o.roles ?? []) {
    await env.DB.prepare("INSERT INTO user_roles (user_id, role) VALUES (?,?)").bind(id, r).run();
  }
  return { id, email };
}

export async function kiraAudit(tindakan: string) {
  const r = await env.DB.prepare("SELECT COUNT(*) n FROM audit_logs WHERE tindakan = ?").bind(tindakan).first<{ n: number }>();
  return r!.n;
}
