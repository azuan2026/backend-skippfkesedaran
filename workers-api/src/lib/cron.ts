import { bersihDraf } from "../routes/bahan";
import { notifikasiHarian } from "./jadual";

/**
 * Satu Cron Trigger setiap jam ("0 * * * *"); tugas dipilih ikut jam waktu Malaysia.
 * (Pelan percuma: 5 cron setiap akaun — guna satu sahaja.)
 */
export async function jalankanJadual(env: Env, masa: Date) {
  const jamMyt = (masa.getUTCHours() + 8) % 24;
  const tugas: Promise<unknown>[] = [];
  if (jamMyt === 8) tugas.push(notifikasiHarian(env).then((r) => console.log("[jadual] notifikasi:harian", JSON.stringify(r))));
  if (jamMyt === 3) {
    // Buang sesi tamat tempoh (jimat storan D1).
    const had = Math.floor(masa.getTime() / 1000) - Number(env.SESSION_LIFETIME_MIN || 480) * 60;
    tugas.push(env.DB.prepare("DELETE FROM sessions WHERE last_activity < ?").bind(had).run());
    // Draf bahan yang upload-nya tidak disiapkan (72 jam): batal multipart & buang.
    tugas.push(bersihDraf(env, masa.getTime()).then((n) => console.log("[jadual] bahan:bersih-draf", n)));
  }
  await Promise.all(tugas);
}
