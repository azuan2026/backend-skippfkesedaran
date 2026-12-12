import { cloudflareTest, readD1Migrations } from "@cloudflare/vitest-plugin";
import { defineConfig } from "vitest/config";

export default defineConfig(async () => {
  const migrations = await readD1Migrations("./migrations");
  return {
    plugins: [
      cloudflareTest({
        wrangler: { configPath: "./wrangler.jsonc" },
        miniflare: {
          bindings: {
            TEST_MIGRATIONS: migrations,
            APP_ENV: "testing",
            FRONTEND_URL: "http://localhost:3000",
            SESSION_SECURE_COOKIE: "false",
            DEV_LOGIN: "true",
            ALLOWED_EMAIL_DOMAINS: "moh.gov.my",
            SUPERADMIN_EMAILS: "boss@moh.gov.my",
            GOOGLE_CLIENT_ID: "cid",
            GOOGLE_CLIENT_SECRET: "sec",
          },
        },
      }),
    ],
    test: { setupFiles: ["./test/setup.ts"], testTimeout: 20_000 },
  };
});
