import { Hono } from "hono";
import { z } from "zod";
import { cariPengguna, senaraiPengguna } from "../lib/akses";
import { sekarang } from "../lib/asas";
import { auditStmt } from "../lib/audit";
import { RalatHttp, badanJson, kueri, sahkan } from "../lib/http";
import { PERANAN, STATUS_PENGGUNA, type AppEnv, type Pengguna } from "../lib/jenis";
import { pastikanXsrf, penggunaWajib, peranan, wajibLogin } from "../lib/sesi";

const keAdminApi = (u: Pengguna) => ({
  id: u.id, name: u.name, email: u.email, image: u.avatar, status: u.status,
  jawatan: u.jawatan, gred: u.gred, createdAt: u.created_at, roles: u.roles,
});

/** GET /api/me — dibenarkan untuk akaun belum aktif (halaman /menunggu). */
export const laluanMe = new Hono<AppEnv>().get("/", wajibLogin(true), async (c) => {
  const u = penggunaWajib(c);
  const caw = u.cawangan_id
    ? await c.env.DB.prepare("SELECT id, nama FROM cawangan WHERE id = ?").bind(u.cawangan_id).first<{ id: string; nama: string }>()
    : null;
  pastikanXsrf(c);
  return c.json({
    user: {
      id: u.id, name: u.name, email: u.email, image: u.avatar, status: u.status,
      jawatan: u.jawatan, gred: u.gred, cawangan: caw ? { id: caw.id, nama: caw.nama } : null,
    },
    roles: u.roles,
  });
});

/** GET /api/pegawai — direktori pegawai aktif dalam cawangan (pilih PIC / pegawai terlibat). */
export const laluanPegawai = new Hono<AppEnv>().get("/", wajibLogin(), async (c) => {
  const me = penggunaWajib(c);
  const r = await c.env.DB.prepare(
    "SELECT id, name, email, jawatan FROM users WHERE status = 'aktif' AND cawangan_id = ? ORDER BY name COLLATE NOCASE",
  ).bind(me.cawangan_id ?? c.env.DEFAULT_CAWANGAN_ID).all();
  return c.json({ data: r.results });
});

/** /api/admin/users — superadmin sahaja. */
export const laluanAdminPengguna = new Hono<AppEnv>()
  .use(wajibLogin(), peranan("superadmin"))
  .get("/", async (c) => {
    const q = sahkan(
      z.object({
        status: z.enum(STATUS_PENGGUNA, { error: "Status tidak sah." }).nullish(),
        q: z.string().max(200).nullish(),
      }),
      kueri(c),
    );
    const syarat = ["1=1"];
    const nilai: unknown[] = [];
    if (q.status) {
      syarat.push("u.status = ?");
      nilai.push(q.status);
    }
    if (q.q) {
      const corak = `%${q.q.replace(/[\\%_]/g, (m) => `\\${m}`)}%`;
      syarat.push("(u.name LIKE ? ESCAPE '\\' OR u.email LIKE ? ESCAPE '\\')");
      nilai.push(corak, corak);
    }
    const users = await senaraiPengguna(c.env.DB, syarat.join(" AND "), nilai);
    return c.json({ data: users.map(keAdminApi) });
  })
  .patch("/:id", async (c) => {
    const me = penggunaWajib(c);
    const db = c.env.DB;
    const sasaran = await cariPengguna(db, "u.id = ?", c.req.param("id"));
    if (!sasaran) throw new RalatHttp(404, { error: "not_found", message: "Pengguna tidak dijumpai." });

    const data = sahkan(
      z.object({
        status: z.enum(STATUS_PENGGUNA, { error: "Status tidak sah." }).optional(),
        roles: z.array(z.enum(PERANAN, { error: "Peranan tidak sah." }), { error: "Peranan tidak sah." })
          .min(1, { error: "Sekurang-kurangnya satu peranan." }).optional(),
        jawatan: z.string({ error: "Jawatan tidak sah." }).max(200).nullable().optional(),
        gred: z.string({ error: "Gred tidak sah." }).max(20).nullable().optional(),
      }),
      await badanJson(c),
    );
    if (Object.keys(data).length === 0) throw new RalatHttp(422, { error: "validation", message: "Tiada perubahan." });

    if (sasaran.id === me.id) {
      if (data.status && data.status !== "aktif") {
        throw new RalatHttp(400, { error: "self_lockout", message: "Anda tidak boleh nyahaktif akaun sendiri." });
      }
      if (data.roles && !data.roles.includes("superadmin")) {
        throw new RalatHttp(400, { error: "self_lockout", message: "Anda tidak boleh buang peranan superadmin sendiri." });
      }
    }

    const stmts: D1PreparedStatement[] = [];
    const kini = sekarang();
    const set: string[] = [];
    const nilai: unknown[] = [];
    for (const k of ["status", "jawatan", "gred"] as const) {
      if (k in data) {
        set.push(`${k} = ?`);
        nilai.push(data[k] ?? null);
      }
    }
    if (set.length) {
      stmts.push(db.prepare(`UPDATE users SET ${set.join(", ")}, updated_at = ? WHERE id = ?`).bind(...nilai, kini, sasaran.id));
    }
    // Aktifkan tanpa peranan → beri peranan asas `pegawai`.
    let roles: string[] | null = data.roles ? [...new Set(data.roles)] : null;
    if (!roles && data.status === "aktif" && sasaran.roles.length === 0) roles = ["pegawai"];
    if (roles) {
      stmts.push(db.prepare("DELETE FROM user_roles WHERE user_id = ?").bind(sasaran.id));
      for (const r of roles) stmts.push(db.prepare("INSERT INTO user_roles (user_id, role) VALUES (?, ?)").bind(sasaran.id, r));
    }
    // Nyahaktif → tamatkan semua sesi serta-merta.
    if (data.status === "nyahaktif") stmts.push(db.prepare("DELETE FROM sessions WHERE user_id = ?").bind(sasaran.id));

    if (data.status && data.status !== sasaran.status) {
      stmts.push(auditStmt(db, me.id, `pengguna.status.${data.status}`, "user", sasaran.id, {
        dari: sasaran.status, ke: data.status, email: sasaran.email,
      }));
    }
    if (data.roles) {
      stmts.push(auditStmt(db, me.id, "pengguna.peranan.tukar", "user", sasaran.id, {
        dari: sasaran.roles, ke: [...new Set(data.roles)], email: sasaran.email,
      }));
    }
    if ("jawatan" in data || "gred" in data) {
      const ke: Record<string, unknown> = {};
      if ("jawatan" in data) ke.jawatan = data.jawatan ?? null;
      if ("gred" in data) ke.gred = data.gred ?? null;
      stmts.push(auditStmt(db, me.id, "pengguna.kemaskini", "user", sasaran.id, {
        dari: { jawatan: sasaran.jawatan, gred: sasaran.gred }, ke, email: sasaran.email,
      }));
    }
    await db.batch(stmts);
    return c.json({ ok: true });
  });

/** /api/admin/audit-logs — superadmin sahaja. */
export const laluanAuditLog = new Hono<AppEnv>()
  .use(wajibLogin(), peranan("superadmin"))
  .get("/", async (c) => {
    const tarikh = z.string().refine((s) => !Number.isNaN(Date.parse(s)), { error: "Tarikh tidak sah." });
    const q = sahkan(
      z.object({
        tindakan: z.string().max(100).nullish(),
        userId: z.string().max(26).nullish(),
        dari: tarikh.nullish(),
        hingga: tarikh.nullish(),
        page: z.coerce.number().int().min(1).nullish(),
        pageSize: z.coerce.number().int().min(1).max(200).nullish(),
      }),
      kueri(c),
    );
    const page = q.page ?? 1;
    const size = q.pageSize ?? 50;
    const syarat = ["1=1"];
    const nilai: unknown[] = [];
    if (q.tindakan) {
      syarat.push("l.tindakan LIKE ? ESCAPE '\\'");
      nilai.push(`${q.tindakan.replace(/[\\%_]/g, (m) => `\\${m}`)}%`);
    }
    if (q.userId) {
      syarat.push("l.user_id = ?");
      nilai.push(q.userId);
    }
    if (q.dari) {
      syarat.push("l.created_at >= ?");
      nilai.push(q.dari);
    }
    if (q.hingga) {
      syarat.push("l.created_at <= ?");
      nilai.push(q.hingga);
    }
    const where = syarat.join(" AND ");
    const [jumlah, baris] = await c.env.DB.batch([
      c.env.DB.prepare(`SELECT COUNT(*) AS n FROM audit_logs l WHERE ${where}`).bind(...nilai),
      c.env.DB.prepare(
        `SELECT l.*, u.name AS u_name, u.email AS u_email FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id
         WHERE ${where} ORDER BY l.created_at DESC, l.id DESC LIMIT ? OFFSET ?`,
      ).bind(...nilai, size, (page - 1) * size),
    ]);
    type Baris = { id: number; user_id: string | null; tindakan: string; entiti: string; entiti_id: string | null;
      data: string | null; ip: string | null; created_at: string; u_name: string | null; u_email: string | null };
    return c.json({
      data: (baris!.results as Baris[]).map((l) => ({
        id: l.id, tindakan: l.tindakan, entiti: l.entiti, entitiId: l.entiti_id,
        data: l.data === null ? null : JSON.parse(l.data), ip: l.ip, createdAt: l.created_at,
        pengguna: l.user_id ? { id: l.user_id, name: l.u_name, email: l.u_email } : null,
      })),
      page,
      pageSize: size,
      total: (jumlah!.results[0] as { n: number }).n,
    });
  });
