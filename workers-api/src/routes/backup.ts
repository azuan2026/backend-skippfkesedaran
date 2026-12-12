import { Hono } from "hono";
import { auditStmt } from "../lib/audit";
import { backupD1 } from "../lib/backup";
import { RalatHttp } from "../lib/http";
import type { AppEnv } from "../lib/jenis";
import { penggunaWajib, peranan, wajibLogin } from "../lib/sesi";

/**
 * /api/admin/backup — superadmin sahaja.
 * GET: 30 log backup terkini. POST: jalankan backup sekarang (cth. sebelum migrasi / latihan pulih).
 */
export const laluanAdminBackup = new Hono<AppEnv>()
  .use(wajibLogin(), peranan("superadmin"))
  .get("/", async (c) => {
    const r = await c.env.DB.prepare(
      `SELECT id, tarikh, prefix, status, bil_jadual AS bilJadual, bil_baris AS bilBaris, saiz, mesej,
              user_id AS userId, created_at AS createdAt, updated_at AS updatedAt
         FROM backup_log ORDER BY id DESC LIMIT 30`,
    ).all();
    return c.json({ data: r.results });
  })
  .post("/", async (c) => {
    const me = penggunaWajib(c);
    const sedang = await c.env.DB.prepare(
      "SELECT 1 FROM backup_log WHERE status = 'diproses' AND created_at > ?",
    ).bind(new Date(Date.now() - 10 * 60000).toISOString()).first();
    if (sedang) throw new RalatHttp(409, { error: "conflict", message: "Backup sedang dijalankan. Cuba lagi sebentar." });
    const r = await backupD1(c.env, me.id);
    await auditStmt(c.env.DB, me.id, "backup.d1", "backup_log", r.id, { status: r.status, prefix: r.prefix }).run();
    return c.json({ data: r }, r.status === "siap" ? 201 : 500);
  });
