import { buatApp } from "./app";

const app = buatApp();

export default {
  fetch: app.fetch,
  // Tugas berjadual (pinjaman lewat, notifikasi, pembersihan) ditambah dalam fasa seterusnya.
  async scheduled(_c, env, ctx) {
    // Buang sesi tamat tempoh (jimat storan D1).
    const had = Math.floor(Date.now() / 1000) - Number(env.SESSION_LIFETIME_MIN || 480) * 60;
    ctx.waitUntil(env.DB.prepare("DELETE FROM sessions WHERE last_activity < ?").bind(had).run());
  },
} satisfies ExportedHandler<Env>;
