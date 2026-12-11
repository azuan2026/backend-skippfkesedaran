import { z } from "zod";
import { keUtc } from "./masa";

/** Integer gaya Laravel: nombor atau rentetan nombor. */
export const intL = (mesej = "Mesti nombor bulat.") =>
  z.preprocess((v) => (typeof v === "string" && /^-?\d+$/.test(v) ? Number(v) : v), z.number({ error: mesej }).int({ error: mesej }));

/** Tarikh/masa yang boleh dihurai → ISO UTC. */
export const tarikhL = (mesej = "Tarikh tidak sah.") =>
  z.string({ error: mesej }).refine((s) => keUtc(s) !== null, { error: mesej }).transform((s) => keUtc(s)!);

/** Tukar ralat zod kepada peta medan → mesej (format Laravel). */
export function ralatZod(r: z.ZodError, ke: Record<string, string[]> = {}) {
  for (const i of r.issues) {
    const k = i.path.join(".") || "_";
    (ke[k] ??= []).push(i.message);
  }
  return ke;
}
