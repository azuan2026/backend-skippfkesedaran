import { sekarang } from "./asas";

/** Pernyataan audit (append-only) — boleh dimasukkan dalam db.batch() bersama perubahan lain. */
export function auditStmt(
  db: D1Database,
  userId: string | null,
  tindakan: string,
  entiti: string,
  entitiId: string | number | null = null,
  data: unknown = null,
  ip: string | null = null,
): D1PreparedStatement {
  return db
    .prepare("INSERT INTO audit_logs (user_id, tindakan, entiti, entiti_id, data, ip, created_at) VALUES (?,?,?,?,?,?,?)")
    .bind(userId, tindakan, entiti, entitiId === null ? null : String(entitiId), data === null ? null : JSON.stringify(data), ip, sekarang());
}

export async function audit(...args: Parameters<typeof auditStmt>): Promise<void> {
  await auditStmt(...args).run();
}
