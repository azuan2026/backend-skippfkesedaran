/**
 * Backend production (Cloudflare Containers).
 *
 * - Satu container Laravel (FrankenPHP + queue worker) diurus oleh Durable Object `Backend` ("utama").
 * - Container bangun bila ada permintaan dan tidur selepas TIDUR_MS tanpa aktiviti.
 *   Sementara job queue masih ada (cth. proses video), alarm memastikan ia tidak ditidurkan.
 * - Cron Trigger menggantikan `schedule:work`: arahan dijalankan dengan exec() ikut jam (MYT).
 * - Worker ini tiada URL awam (workers_dev=false); frontend memanggilnya melalui service binding.
 */
import { DurableObject } from "cloudflare:workers";

const PORT = 8000;
const TIDUR_MS = 20 * 60_000;
const SEMAK_ANTRIAN_MS = 10 * 60_000;
const SEDIA_MAKS_MS = 180_000;

type Instance = "lite" | "basic" | "standard-1" | "standard-2" | "standard-3" | "standard-4";

export class Backend extends DurableObject<Env> {
  private sedia: Promise<void> | null = null;

  constructor(ctx: DurableObjectState, env: Env) {
    super(ctx, env);
    const c = ctx.container;
    // Tetapan tamat tempoh hilang bila Durable Object dimulakan semula
    if (c?.running) void ctx.blockConcurrencyWhile(() => c.setInactivityTimeout(TIDUR_MS));
  }

  private get bekas(): Container {
    const c = this.ctx.container;
    if (!c) throw new Error("Container tidak dikonfigurasi");
    return c;
  }

  /** Semua nilai string Worker (vars + secrets) menjadi env Laravel. Binding (objek) diabaikan. */
  private envLaravel(): Record<string, string> {
    const out: Record<string, string> = {};
    for (const [k, v] of Object.entries(this.env as unknown as Record<string, unknown>)) {
      if (typeof v === "string" && k !== "CONTAINER_INSTANCE") out[k] = v;
    }
    return out;
  }

  private pastikanSedia(): Promise<void> {
    this.sedia ??= this.mula().catch((e) => {
      this.sedia = null;
      throw e;
    });
    return this.sedia;
  }

  private async mula(): Promise<void> {
    const c = this.bekas;
    if (!c.running) {
      c.start({
        image: c.images.base,
        instance: (this.env.CONTAINER_INSTANCE || "standard-1") as Instance,
        enableInternet: true, // Postgres terurus, R2, Google OAuth
        env: this.envLaravel(),
      });
    }
    await c.setInactivityTimeout(TIDUR_MS);
    // Migrasi dijalankan semasa mula: tunggu sehingga /up menjawab
    const tamat = Date.now() + SEDIA_MAKS_MS;
    for (;;) {
      try {
        const r = await c.getTcpPort(PORT).fetch("http://container/up", { signal: AbortSignal.timeout(2000) });
        if (r.ok) break;
      } catch {
        // belum mendengar
      }
      if (Date.now() > tamat) throw new Error(`Container tidak sedia dalam ${SEDIA_MAKS_MS / 1000}s`);
      await new Promise((s) => setTimeout(s, 500));
    }
    c.monitor()
      .catch((e: unknown) => console.error("container berhenti:", e))
      .finally(() => {
        this.sedia = null;
      });
  }

  override async fetch(request: Request): Promise<Response> {
    try {
      await this.pastikanSedia();
    } catch (e) {
      console.error(e);
      return Response.json({ message: "Pelayan sedang dimulakan. Cuba lagi sebentar." }, { status: 503, headers: { "Retry-After": "10" } });
    }
    const url = new URL(request.url);
    const res = await this.bekas.getTcpPort(PORT).fetch(new Request(`http://container${url.pathname}${url.search}`, request));
    // Semak queue kemudian: jangan tidurkan container jika masih ada job
    if ((await this.ctx.storage.getAlarm()) === null) await this.ctx.storage.setAlarm(Date.now() + SEMAK_ANTRIAN_MS);
    return res;
  }

  override async alarm(): Promise<void> {
    if (!this.bekas.running) return;
    const baki = Number((await this.artisan(["antrian:baki"])).trim()) || 0;
    if (baki > 0) {
      // Aktiviti alarm + tetapan semula tamat tempoh memastikan container kekal hidup
      await this.bekas.setInactivityTimeout(TIDUR_MS);
      await this.ctx.storage.setAlarm(Date.now() + SEMAK_ANTRIAN_MS);
    }
  }

  /** Jalankan `php artisan ...` dalam container, pulangkan stdout. */
  private async artisan(args: string[]): Promise<string> {
    return this.exec(["php", "artisan", ...args]);
  }

  private async exec(cmd: string[]): Promise<string> {
    const p = await this.bekas.exec(cmd, { cwd: "/app", env: this.envLaravel(), stderr: "combined" });
    const { stdout, exitCode } = await p.output();
    const out = new TextDecoder().decode(stdout);
    if (exitCode !== 0) throw new Error(`${cmd.join(" ")} gagal (${exitCode}): ${out.slice(-2000)}`);
    return out;
  }

  /** Tugas berjadual ikut jam Malaysia. Setiap tugas idempotent; kegagalan satu tidak menghalang yang lain. */
  async jadual(jamMyt: number): Promise<string[]> {
    await this.pastikanSedia();
    const tugas: string[][] = [["php", "artisan", "pinjaman:semak-lewat"]];
    if (jamMyt === 8) tugas.push(["php", "artisan", "notifikasi:harian"]);
    if (jamMyt === 3) tugas.push(["php", "artisan", "bahan:bersih-draf"], ["php", "artisan", "slide:bersih"], ["backup", "once"]);
    const log: string[] = [];
    for (const t of tugas) {
      try {
        log.push(`OK ${t.join(" ")}: ${(await this.exec(t)).trim().slice(-500)}`);
      } catch (e) {
        log.push(`GAGAL ${String(e)}`);
      }
    }
    return log;
  }
}

export default {
  async fetch(request, env): Promise<Response> {
    return env.BACKEND.getByName("utama").fetch(request);
  },

  async scheduled(controller, env, ctx): Promise<void> {
    const jamMyt = (new Date(controller.scheduledTime).getUTCHours() + 8) % 24;
    ctx.waitUntil(
      env.BACKEND.getByName("utama")
        .jadual(jamMyt)
        .then((log) => console.log(`[jadual ${jamMyt}:00 MYT]`, log.join(" | "))),
    );
  },
} satisfies ExportedHandler<Env>;
