import { auditStmt } from "./audit";
import { sekarang, ulid } from "./asas";
import type { Pengguna } from "./jenis";

/** Domain akaun Google peribadi: tiada claim `hd`. */
export const DOMAIN_PENGGUNA = ["gmail.com", "googlemail.com"];

export const senaraiDomain = (env: Env): string[] =>
  String(env.ALLOWED_EMAIL_DOMAINS ?? "moh.gov.my")
    .split(",")
    .map((d) => d.trim().toLowerCase())
    .filter(Boolean);

export const senaraiSuperadmin = (env: Env): string[] =>
  String(env.SUPERADMIN_EMAILS ?? "")
    .split(",")
    .map((e) => e.trim().toLowerCase())
    .filter(Boolean);

/** Domain emel (huruf kecil), atau null jika format tidak sah. */
export function domainEmel(emel: string | null | undefined): string | null {
  if (!emel) return null;
  const p = emel.trim().toLowerCase().split("@");
  return p.length === 2 && p[0] !== "" && p[1] !== "" ? p[1]! : null;
}

export function emelDibenarkan(emel: string | null | undefined, domains: string | string[]): boolean {
  const senarai = (Array.isArray(domains) ? domains : [domains]).map((d) => d.toLowerCase());
  const d = domainEmel(emel);
  return d !== null && senarai.includes(d);
}

export const domainPengguna = (d: string) => DOMAIN_PENGGUNA.includes(d.toLowerCase());

export const teksDomain = (env: Env) => senaraiDomain(env).map((d) => `@${d}`).join(" atau ");

export const devLoginAktif = (env: Env) => env.DEV_LOGIN === "true" && env.APP_ENV !== "production";

export class LoginDitolak extends Error {
  constructor(
    public sebab: string,
    mesej: string,
  ) {
    super(mesej);
  }
}

const PILIH_PENGGUNA = `SELECT u.id, u.name, u.email, u.avatar, u.status, u.jawatan, u.gred, u.cawangan_id, u.created_at,
  (SELECT json_group_array(role) FROM (SELECT role FROM user_roles WHERE user_id = u.id ORDER BY rowid)) AS roles
  FROM users u`;

type BarisPengguna = Omit<Pengguna, "roles"> & { roles: string };
export const kePengguna = (b: BarisPengguna): Pengguna => ({ ...b, roles: JSON.parse(b.roles) });

export async function cariPengguna(db: D1Database, where: string, ...nilai: unknown[]): Promise<Pengguna | null> {
  const b = await db.prepare(`${PILIH_PENGGUNA} WHERE ${where}`).bind(...nilai).first<BarisPengguna>();
  return b ? kePengguna(b) : null;
}

export async function senaraiPengguna(db: D1Database, where: string, nilai: unknown[], order = "u.name COLLATE NOCASE"): Promise<Pengguna[]> {
  const r = await db.prepare(`${PILIH_PENGGUNA} WHERE ${where} ORDER BY ${order}`).bind(...nilai).all<BarisPengguna>();
  return r.results.map(kePengguna);
}

type Profil = { name?: string | null; avatar?: string | null; google_id?: string | null };

/**
 * Cari atau daftar pengguna semasa log masuk (setara UserProvisioner Laravel):
 * domain mesti tepat; pengguna baharu → `menunggu`, kecuali SUPERADMIN_EMAILS → `aktif` + superadmin;
 * `nyahaktif` tidak boleh log masuk.
 */
export async function selesaikanPengguna(env: Env, emelAsal: string, profil: Profil = {}): Promise<Pengguna> {
  const emel = emelAsal.trim().toLowerCase();
  if (!emelDibenarkan(emel, senaraiDomain(env))) {
    throw new LoginDitolak("domain_not_allowed", `Hanya emel ${teksDomain(env)} dibenarkan.`);
  }
  const db = env.DB;
  let p = await cariPengguna(db, "u.email = ?", emel);

  if (!p) {
    const id = ulid();
    const superadmin = senaraiSuperadmin(env).includes(emel);
    const kini = sekarang();
    const stmts = [
      db
        .prepare(
          `INSERT INTO users (id, name, email, avatar, google_id, status, cawangan_id, email_verified_at, created_at, updated_at)
           VALUES (?,?,?,?,?,?,?,?,?,?)`,
        )
        .bind(id, profil.name || emel.split("@")[0], emel, profil.avatar ?? null, profil.google_id ?? null,
          superadmin ? "aktif" : "menunggu", env.DEFAULT_CAWANGAN_ID || "cpf-pahang", kini, kini, kini),
    ];
    if (superadmin) {
      for (const r of ["superadmin", "pegawai"]) {
        stmts.push(db.prepare("INSERT INTO user_roles (user_id, role) VALUES (?, ?)").bind(id, r));
      }
    }
    stmts.push(auditStmt(db, id, "pengguna.daftar", "user", id, { email: emel }));
    await db.batch(stmts);
    p = (await cariPengguna(db, "u.id = ?", id))!;
  } else if (profil.google_id || profil.avatar) {
    // Kemas kini profil Google tanpa menyentuh status/peranan.
    await db
      .prepare("UPDATE users SET google_id = COALESCE(?, google_id), avatar = COALESCE(?, avatar), updated_at = ? WHERE id = ?")
      .bind(profil.google_id ?? null, profil.avatar ?? null, sekarang(), p.id)
      .run();
  }

  if (p.status === "nyahaktif") {
    throw new LoginDitolak("akaun_nyahaktif", "Akaun anda telah dinyahaktif. Sila hubungi pentadbir.");
  }
  return p;
}
