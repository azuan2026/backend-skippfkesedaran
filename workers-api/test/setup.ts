import { applyD1Migrations } from "cloudflare:test";
import { env } from "cloudflare:workers";
import { beforeEach } from "vitest";
import { tetapMasa } from "../src/lib/asas";
import { googlePalsu } from "./bantu";

declare global {
  namespace Cloudflare {
    interface Env {
      TEST_MIGRATIONS: import("cloudflare:test").D1Migration[];
    }
  }
}

/** DB bersih untuk setiap ujian: buang semua jadual, kemudian jalankan semula migrasi. */
beforeEach(async () => {
  googlePalsu.profil = null;
  tetapMasa(null);
  const r = await env.DB.prepare(
    "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name NOT LIKE '_cf_%' ORDER BY rowid DESC",
  ).all<{ name: string }>();
  if (r.results.length) {
    await env.DB.batch([
      env.DB.prepare("PRAGMA defer_foreign_keys = on"),
      ...r.results.map((t) => env.DB.prepare(`DROP TABLE IF EXISTS "${t.name}"`)),
    ]);
  }
  await applyD1Migrations(env.DB, env.TEST_MIGRATIONS);
});
