import { beforeEach, describe, expect, it } from "vitest";
import { Klien, buatPengguna, db, kiraAudit } from "./bantu";

let superK: Klien;
let superId: string;
let pending: { id: string; email: string };

beforeEach(async () => {
  superId = (await buatPengguna({ email: "super@moh.gov.my", name: "Super", roles: ["superadmin", "pegawai"] })).id;
  pending = await buatPengguna({ email: "baru@moh.gov.my", name: "Pegawai Baru", status: "menunggu" });
  superK = await new Klien().sebagai("super@moh.gov.my");
});

const peranan = async (id: string) =>
  (await db().prepare("SELECT role FROM user_roles WHERE user_id = ? ORDER BY role").bind(id).all<{ role: string }>()).results.map((r) => r.role);

describe("akses", () => {
  it.each(["/api/ref/daerah", "/api/admin/users", "/api/admin/audit-logs"])("belum aktif ditolak: %s", async (path) => {
    const r = await (await new Klien().sebagai("baru@moh.gov.my")).get(path);
    expect(r.status).toBe(403);
    expect(r.body.error).toBe("inactive");
  });

  it("/me tanpa sesi → 401", async () => {
    expect((await new Klien().get("/api/me")).status).toBe(401);
  });

  it.each(["penyelaras", "pengurus_stor", "pegawai"] as const)("selain superadmin ditolak dari panel admin: %s", async (role) => {
    const u = await buatPengguna({ roles: [role] });
    const k = await new Klien().sebagai(u.email);
    const r = await k.get("/api/admin/users");
    expect(r.status).toBe(403);
    expect(r.body.error).toBe("forbidden");
    expect((await k.get("/api/admin/audit-logs")).status).toBe(403);
    expect((await k.patch(`/api/admin/users/${pending.id}`, { status: "aktif" })).status).toBe(403);
  });
});

describe("pengurusan pengguna", () => {
  it("senarai & tapis", async () => {
    const r = await superK.get("/api/admin/users?status=menunggu");
    expect(r.status).toBe(200);
    expect(r.body.data).toHaveLength(1);
    expect(Object.keys(r.body.data[0]).sort()).toEqual(
      ["createdAt", "email", "gred", "id", "image", "jawatan", "name", "roles", "status"],
    );
    expect(r.body.data[0].email).toBe("baru@moh.gov.my");
    expect((await superK.get("/api/admin/users?q=BARU")).body.data).toHaveLength(1);
  });

  it("aktifkan → status aktif + peranan pegawai + audit", async () => {
    expect((await superK.patch(`/api/admin/users/${pending.id}`, { status: "aktif" })).status).toBe(200);
    expect(await peranan(pending.id)).toEqual(["pegawai"]);
    expect(await kiraAudit("pengguna.status.aktif")).toBe(1);
    expect((await (await new Klien().sebagai(pending.email)).get("/api/ref/daerah")).status).toBe(200);
  });

  it("tukar peranan direkod dengan nilai lama & baharu", async () => {
    await db().prepare("INSERT INTO user_roles (user_id, role) VALUES (?, 'pegawai')").bind(pending.id).run();
    expect((await superK.patch(`/api/admin/users/${pending.id}`, { roles: ["pegawai", "pengurus_stor"] })).status).toBe(200);
    expect(await peranan(pending.id)).toEqual(["pegawai", "pengurus_stor"]);
    const log = await db().prepare("SELECT data FROM audit_logs WHERE tindakan = 'pengguna.peranan.tukar'").first<{ data: string }>();
    expect(JSON.parse(log!.data)).toMatchObject({ dari: ["pegawai"], ke: ["pegawai", "pengurus_stor"] });
  });

  it.each([
    ["tidak wujud", { roles: ["raja"] }],
    ["kosong", { roles: [] }],
    ["status salah", { status: "entah" }],
    ["tiada perubahan", {}],
  ])("tidak sah ditolak: %s", async (_n, body) => {
    expect((await superK.patch(`/api/admin/users/${pending.id}`, body)).status).toBe(422);
  });

  it("nyahaktif → semua sesi dipadam & akses ditolak", async () => {
    await db().prepare("UPDATE users SET status = 'aktif' WHERE id = ?").bind(pending.id).run();
    const k = await new Klien().sebagai(pending.email);
    expect((await superK.patch(`/api/admin/users/${pending.id}`, { status: "nyahaktif" })).status).toBe(200);
    expect((await db().prepare("SELECT COUNT(*) n FROM sessions WHERE user_id = ?").bind(pending.id).first<{ n: number }>())!.n).toBe(0);
    expect((await k.get("/api/ref/daerah")).status).toBe(401);
  });

  it.each([[{ status: "nyahaktif" }], [{ roles: ["pegawai"] }]])("tidak boleh kunci diri sendiri: %j", async (body) => {
    const r = await superK.patch(`/api/admin/users/${superId}`, body);
    expect(r.status).toBe(400);
    expect(r.body.error).toBe("self_lockout");
  });

  it("kemas kini jawatan & gred", async () => {
    expect((await superK.patch(`/api/admin/users/${pending.id}`, { jawatan: "Pegawai Farmasi", gred: "UF48" })).status).toBe(200);
    expect(await db().prepare("SELECT jawatan, gred FROM users WHERE id = ?").bind(pending.id).first())
      .toEqual({ jawatan: "Pegawai Farmasi", gred: "UF48" });
    expect(await kiraAudit("pengguna.kemaskini")).toBe(1);
  });

  it("pengguna tidak wujud → 404", async () => {
    expect((await superK.patch("/api/admin/users/tiada", { status: "aktif" })).status).toBe(404);
  });

  it("direktori pegawai: aktif dalam cawangan sahaja", async () => {
    const r = await superK.get("/api/pegawai");
    expect(r.body.data.map((u: { email: string }) => u.email)).toEqual(["super@moh.gov.my"]);
  });
});

describe("audit log", () => {
  it("lihat, tapis & muka surat", async () => {
    const tulis = (t: string) =>
      db().prepare("INSERT INTO audit_logs (user_id, tindakan, entiti, created_at) VALUES (?, ?, 'x', ?)")
        .bind(superId, t, new Date(Date.now() + 1000 * Math.random()).toISOString()).run();
    await tulis("rujukan.cipta");
    await db().prepare("INSERT INTO audit_logs (user_id, tindakan, entiti, created_at) VALUES (?, 'rujukan.kemaskini', 'x', '2099-01-01T00:00:00.000Z')")
      .bind(superId).run();
    const r = await superK.get("/api/admin/audit-logs?tindakan=rujukan");
    expect(r.body.total).toBe(2);
    expect(r.body.data[0].tindakan).toBe("rujukan.kemaskini");
    expect(r.body.data[0].pengguna.name).toBe("Super");
    // 2 rujukan + 1 auth.login (superK)
    const p = await superK.get("/api/admin/audit-logs?pageSize=1&page=2");
    expect(p.body).toMatchObject({ total: 3, page: 2 });
    expect(p.body.data).toHaveLength(1);
  });

  it("audit log tidak boleh diubah atau dipadam", async () => {
    await expect(db().prepare("UPDATE audit_logs SET tindakan = 'z'").run()).rejects.toThrow(/tidak boleh diubah/);
    await expect(db().prepare("DELETE FROM audit_logs").run()).rejects.toThrow(/tidak boleh dipadam/);
  });

  it("wildcard dalam carian tindakan tidak disalah guna", async () => {
    expect((await superK.get("/api/admin/audit-logs?tindakan=%25")).body.total).toBe(0);
  });
});
