import { wajibLogin } from "./lib/sesi";
import { Hono } from "hono";
import { googleSebenar, type KlienGoogle } from "./lib/google";
import { RalatHttp } from "./lib/http";
import type { AppEnv } from "./lib/jenis";
import { csrf, muatSesi } from "./lib/sesi";
import { laluanAuth } from "./routes/auth";
import { laluanAdminBackup } from "./routes/backup";
import { laluanBahan, laluanStoran, senaraiZipEvent } from "./routes/bahan";
import { laluanDashboard } from "./routes/dashboard";
import { laluanEvent } from "./routes/event";
import { laluanInventori } from "./routes/inventori";
import { laluanPinjaman } from "./routes/pinjaman";
import { laluanAdminPengguna, laluanAuditLog, laluanMe, laluanPegawai } from "./routes/pengguna";
import { laluanRujukan } from "./routes/rujukan";
import { laluanSku } from "./routes/sku";
import { laluanSlide } from "./routes/slide";
import { laluanStatistik } from "./routes/statistik";
import { laluanTemplat } from "./routes/templat";

export type Kebergantungan = { google: KlienGoogle };

/** Bina aplikasi API. Kontrak laluan & JSON sama dengan backend Laravel (frontend tidak perlu berubah). */
export function buatApp(dep: Kebergantungan = { google: googleSebenar }) {
  const app = new Hono<AppEnv>();

  app.get("/up", (c) => c.text("OK"));
  app.get("/api/health", (c) => c.json({ ok: true }));

  const api = new Hono<AppEnv>();
  // Login dev dipanggil terus oleh ujian E2E (tanpa Sec-Fetch-Site). Laluan ini 404 dalam production.
  api.use(muatSesi, csrf(["/api/auth/dev-login"]));
  api.route("/auth", laluanAuth(dep.google));
  api.route("/me", laluanMe);
  api.route("/pegawai", laluanPegawai);
  api.route("/ref", laluanRujukan);
  api.get("/events/:id/bahan-zip", wajibLogin(), senaraiZipEvent);
  api.route("/events", laluanEvent);
  api.route("/bahan", laluanBahan);
  api.route("/storan", laluanStoran);
  api.route("/inventori", laluanInventori);
  api.route("/pinjaman", laluanPinjaman);
  api.route("/templat", laluanTemplat);
  api.route("/sku", laluanSku);
  api.route("/statistik", laluanStatistik);
  api.route("/slide", laluanSlide);
  api.route("/dashboard", laluanDashboard);
  api.route("/admin/users", laluanAdminPengguna);
  api.route("/admin/audit-logs", laluanAuditLog);
  api.route("/admin/backup", laluanAdminBackup);
  app.route("/api", api);

  app.notFound((c) => c.json({ message: "Not Found" }, 404));
  app.onError((e, c) => {
    if (e instanceof RalatHttp) return c.json(e.body, e.status as 400);
    console.error(e);
    return c.json({ message: "Server Error" }, 500);
  });
  return app;
}
