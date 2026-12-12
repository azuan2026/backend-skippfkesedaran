import type { z } from "zod";
import { bersihkan } from "./asas";
import type { Ctx } from "./jenis";

/** Ralat yang terus menjadi respons JSON (dibaling dari mana-mana pengendali). */
export class RalatHttp extends Error {
  constructor(
    public status: number,
    public body: Record<string, unknown>,
  ) {
    super(String(body.message ?? body.error ?? status));
  }
}

export const tidakJumpa = (body: Record<string, unknown> = { message: "Not Found" }) => new RalatHttp(404, body);

/** 422 dalam format Laravel: { message, errors: { medan: [mesej] } }. */
export function ralatSah(errors: Record<string, string[]>): RalatHttp {
  const first = Object.values(errors)[0]?.[0] ?? "Data tidak sah.";
  return new RalatHttp(422, { message: first, errors });
}

export async function badanJson(c: Ctx): Promise<Record<string, unknown>> {
  try {
    const b = await c.req.json();
    return b && typeof b === "object" && !Array.isArray(b) ? bersihkan(b as Record<string, unknown>) : {};
  } catch {
    return {};
  }
}

export function kueri(c: Ctx): Record<string, string | null> {
  return bersihkan(c.req.query()) as Record<string, string | null>;
}

/** Sahkan dengan zod; ralat → 422 format Laravel. */
export function sahkan<S extends z.ZodType>(skema: S, data: unknown): z.infer<S> {
  const r = skema.safeParse(data);
  if (r.success) return r.data;
  const errors: Record<string, string[]> = {};
  for (const i of r.error.issues) {
    const k = i.path.join(".") || "_";
    (errors[k] ??= []).push(i.message);
  }
  throw ralatSah(errors);
}

export const ip = (c: Ctx) =>
  c.req.header("x-forwarded-for")?.split(",")[0]?.trim() || c.req.header("cf-connecting-ip") || null;

/**
 * Saiz badan mentah (bait). Content-Length diutamakan; jika tiada (proxy frontend menstrim secara chunked dan
 * membuang header itu), guna `?saiz=` yang dihantar klien. Jika kedua-duanya ada mesti sepadan. Panjang
 * sebenar tetap dikuatkuasakan oleh FixedLengthStream semasa strim ke R2.
 */
export function saizBadan(c: Ctx): number {
  const cl = c.req.header("content-length");
  const q = c.req.query("saiz");
  const nCl = cl ? Number(cl) : 0;
  const nQ = q && /^\d{1,12}$/.test(q) ? Number(q) : 0;
  if (nCl && nQ && nCl !== nQ) throw new RalatHttp(400, { error: "saiz_salah", message: "Saiz fail tidak sepadan." });
  return nCl || nQ;
}
