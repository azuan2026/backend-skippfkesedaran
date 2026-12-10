import type { Context } from "hono";

export const PERANAN = ["superadmin", "penyelaras", "pengurus_stor", "pegawai"] as const;
export type Peranan = (typeof PERANAN)[number];
export const STATUS_PENGGUNA = ["menunggu", "aktif", "nyahaktif"] as const;
export type StatusPengguna = (typeof STATUS_PENGGUNA)[number];

export type Pengguna = {
  id: string;
  name: string;
  email: string;
  avatar: string | null;
  status: StatusPengguna;
  jawatan: string | null;
  gred: string | null;
  cawangan_id: string | null;
  created_at: string;
  roles: Peranan[];
};

/** Env Worker + pembolehubah setiap permintaan. */
export type AppEnv = {
  Bindings: Env;
  Variables: { pengguna: Pengguna | null; sesiId: string | null };
};

export type Ctx = Context<AppEnv>;

export const ada = (p: Pengguna | null | undefined, ...roles: Peranan[]) =>
  !!p && p.roles.some((r) => roles.includes(r));
