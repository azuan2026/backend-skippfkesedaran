/** OAuth Google (authorization code). Diabstrak supaya ujian boleh guna klien palsu. */

export type ProfilGoogle = {
  sub: string;
  email: string;
  email_verified: boolean;
  hd?: string;
  name?: string;
  picture?: string;
};

export interface KlienGoogle {
  urlLogin(env: Env, state: string, redirectUri: string, extra: Record<string, string>): string;
  profil(env: Env, kod: string, redirectUri: string): Promise<ProfilGoogle>;
}

function nyahkodJwt(jwt: string): Record<string, unknown> {
  const bahagian = jwt.split(".")[1];
  if (!bahagian) throw new Error("id_token tidak sah");
  const b64 = bahagian.replace(/-/g, "+").replace(/_/g, "/").padEnd(Math.ceil(bahagian.length / 4) * 4, "=");
  return JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(b64), (ch) => ch.charCodeAt(0))));
}

export const googleSebenar: KlienGoogle = {
  urlLogin(env, state, redirectUri, extra) {
    const q = new URLSearchParams({
      client_id: env.GOOGLE_CLIENT_ID,
      redirect_uri: redirectUri,
      response_type: "code",
      scope: "openid profile email",
      state,
      ...extra,
    });
    return `https://accounts.google.com/o/oauth2/v2/auth?${q}`;
  },

  async profil(env, kod, redirectUri) {
    const res = await fetch("https://oauth2.googleapis.com/token", {
      method: "POST",
      headers: { "content-type": "application/x-www-form-urlencoded" },
      body: new URLSearchParams({
        code: kod,
        client_id: env.GOOGLE_CLIENT_ID,
        client_secret: env.GOOGLE_CLIENT_SECRET,
        redirect_uri: redirectUri,
        grant_type: "authorization_code",
      }),
    });
    if (!res.ok) throw new Error(`Google token ${res.status}`);
    const { id_token } = (await res.json()) as { id_token?: string };
    if (!id_token) throw new Error("Tiada id_token");
    // id_token diterima terus dari endpoint token Google melalui TLS (OIDC §3.1.3.7: pengesahan tandatangan tidak wajib).
    const c = nyahkodJwt(id_token);
    if (c.aud !== env.GOOGLE_CLIENT_ID) throw new Error("aud tidak sepadan");
    if (c.iss !== "https://accounts.google.com" && c.iss !== "accounts.google.com") throw new Error("iss tidak sah");
    if (typeof c.exp === "number" && c.exp * 1000 < Date.now()) throw new Error("id_token tamat");
    return {
      sub: String(c.sub),
      email: String(c.email ?? ""),
      email_verified: c.email_verified === true || c.email_verified === "true",
      hd: typeof c.hd === "string" ? c.hd : undefined,
      name: typeof c.name === "string" ? c.name : undefined,
      picture: typeof c.picture === "string" ? c.picture : undefined,
    };
  },
};
