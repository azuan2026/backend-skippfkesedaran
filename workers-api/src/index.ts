import { buatApp } from "./app";
import { jalankanJadual } from "./lib/cron";

const app = buatApp();

export default {
  fetch: app.fetch,
  async scheduled(c, env, ctx) {
    ctx.waitUntil(jalankanJadual(env, new Date(c.scheduledTime)));
  },
} satisfies ExportedHandler<Env>;
