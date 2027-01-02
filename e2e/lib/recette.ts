import { test as base, expect as baseExpect, type Browser, type BrowserContext, type Locator, type Page, type TestInfo } from "@playwright/test";
import { spawn } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import mysql from "mysql2/promise";
import { CONNUS } from "./rapide.mjs";
import { DB, OFFSET, PHP, ROOT, RUN, backendEnv, baseURL, dbName, mailPort, seedDb } from "./config.mjs";

export const PASSWORD = "Recette123!";
export type Seed = { users: Record<string, number>; sites: Record<string, number>; posts: Record<string, number>; group: number; firm: number };
export const seed: Seed = fs.existsSync(path.join(RUN, "seed.json")) ? JSON.parse(fs.readFileSync(path.join(RUN, "seed.json"), "utf8")) : ({ users: {}, sites: {}, posts: {} } as never);
const HOME: Record<string, RegExp> = { ADMIN: /\/app\//, MANAGER: /\/app\/m\//, SURGEON: /\/app\/s/, INSTRUMENTIST: /\/app\/i/ };

type Mail = { ID: string; To: { Address: string }[]; Subject: string; Attachments: number };
type Watch = { errors: string[]; bad: string[]; calls: Map<string, number> };

/** Requêtes API en cours, par page : une absence à l'écran ne se juge qu'une fois les réponses arrivées. */
const pending = new WeakMap<Page, { n: number; last: number }>();
async function settled(page: Page) {
  const p = pending.get(page); if (!p) return;
  for (const end = Date.now() + 8000; Date.now() < end && !page.isClosed(); await new Promise((r) => setTimeout(r, 50))) if (p.n <= 0 && Date.now() - p.last > 400) return;
}
/** `expect` de Playwright, sauf pour les absences (toHaveCount(0), toBeHidden, not.toBeVisible) : elles attendent la fin des requêtes, sinon une page encore vide les validerait. */
const patientMatchers = (m: any, page: Page, not = false): any => new Proxy(m, { get(t, k) {
  if (k === "not") return patientMatchers(t.not, page, true);
  const f = t[k]; if (typeof f !== "function") return f;
  return async (...a: unknown[]) => { if ((k === "toHaveCount" && a[0] === 0 && !not) || (k === "toBeHidden" && !not) || (k === "toBeVisible" && (not || (a[0] as any)?.visible === false))) await settled(page); return f.apply(t, a); };
} });
export const expect: typeof baseExpect = new Proxy(baseExpect, { apply(t, self, a) { const m = Reflect.apply(t as any, self, a), x = a[0] as any; return x && typeof x.page === "function" && typeof x.locator === "function" ? patientMatchers(m, x.page()) : m; } });

/** Firefox et WebKit abandonnent une navigation lancée pendant la redirection qui suit la connexion : on la relance. */
function patient(page: Page) {
  const goto = page.goto.bind(page);
  page.goto = async (url, options) => { for (let n = 0; ; n++) try { return await goto(url, options); } catch (e) { if (n > 4 || !/interrupted|NS_BINDING_ABORTED|NS_ERROR_FAILURE|ERR_ABORTED|unknown error/.test(String(e))) throw e; await page.waitForTimeout(300); } };
}

/** POST qui ne modifient aucune donnée métier. */
const LECTURES = /\/(auth\/|push\/)|offers-seen|preview|prepare|eligib|evaluate|worklist\/export|\/check|compare/;

export class App {
  readonly url: string;
  readonly pages: { user: string; page: Page; watch: Watch }[] = [];
  /** Erreurs attendues par le scénario (expression régulière sur « 409 POST /api/… » ou sur le message). */
  allowed: RegExp[] = [];
  private contexts: BrowserContext[] = [];
  constructor(readonly i: number, private pool: mysql.Pool, private browser: Browser, readonly info: TestInfo) { this.url = baseURL(i); }

  // ── Données ────────────────────────────────────────────────────────────────
  /** Dernière écriture faite par l'écran, et dernière lecture de la base, de l'API ou des e-mails par le scénario. */
  private ecrit = { at: 0, what: "" }; private lu = 0;
  /** L'écriture de l'écran que le scénario n'a pas relue, sinon une chaîne vide. */
  get nonControle() { return this.ecrit.at > this.lu ? this.ecrit.what : ""; }
  async sql<T = Record<string, any>>(q: string, params: unknown[] = []): Promise<T[]> { if (/^\s*(select|with)\b/i.test(q)) this.lu = Date.now(); return (await this.pool.query(q, params))[0] as T[]; }
  async one<T = any>(q: string, params: unknown[] = []): Promise<T> { return Object.values((await this.sql(q, params))[0] ?? {})[0] as T; }
  async reset() {
    const { all, seeded } = JSON.parse(fs.readFileSync(path.join(RUN, "tables.json"), "utf8"));
    const c = await this.pool.getConnection();
    try {
      await c.query("SET foreign_key_checks=0");
      const [rows] = await c.query(all.filter((t: string) => t !== "doctrine_migration_versions").map((t: string) => `SELECT '${t}' t, EXISTS(SELECT 1 FROM \`${t}\`) n`).join(" UNION ALL "));
      const dirty = (rows as { t: string; n: number }[]).filter((r) => r.n).map((r) => r.t);
      const sql = [...dirty.map((t) => `DELETE FROM \`${t}\``), ...seeded.filter((t: string) => t !== "doctrine_migration_versions").map((t: string) => `INSERT INTO \`${t}\` SELECT * FROM ${seedDb}.\`${t}\``)].join(";");
      await c.query(sql); await c.query("SET foreign_key_checks=1");
    } finally { c.release(); }
    await fetch(`http://127.0.0.1:${mailPort(this.i)}/api/v1/messages`, { method: "DELETE" });
  }
  /** Appel API de PRÉPARATION (jamais la vérification du scénario, qui passe par le navigateur). */
  async api(user: string, method: string, url: string, body?: unknown): Promise<{ status: number; body: any }> {
    const key = `tok:${user}`;
    this.tokens[key] ??= (await (await fetch(`${this.url}/api/auth/login`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ email: `${user.toLowerCase()}@surgicalhub.test`, password: PASSWORD }) })).json()).token;
    const r = await fetch(`${this.url}${url}`, { method, headers: { "Content-Type": "application/json", Authorization: `Bearer ${this.tokens[key]}` }, body: body === undefined ? undefined : JSON.stringify(body) });
    if (method === "GET") this.lu = Date.now();
    const t = await r.text(); let j: any = t; try { j = JSON.parse(t); } catch { /* texte */ }
    return { status: r.status, body: j };
  }
  private tokens: Record<string, string> = {};
  /** Traite la file de messages comme le ferait le worker de production, jusqu'à ce qu'elle soit vide. */
  /** `env` : réglages d'un passage seulement, par exemple un serveur d'e-mail injoignable. */
  async worker(env: Record<string, string> = {}) {
    // L'écran peut lire la fin d'une action avant que sa requête n'ait déposé son message.
    await Promise.all(this.pages.map(({ page }) => settled(page)));
    for (let n = 0; n < 6; n++) {
      const [[{ n: waiting }]] = (await this.pool.query("SELECT COUNT(*) n FROM messenger_messages WHERE queue_name<>'failed' AND delivered_at IS NULL AND available_at<=UTC_TIMESTAMP()")) as any;
      if (!waiting) return;
      await this.run(env, "messenger:consume", "async", `--limit=${waiting}`, "--time-limit=40", "-q");
    }
  }
  async console(...args: string[]): Promise<string> { return this.run({}, ...args); }
  private async run(env: Record<string, string>, ...args: string[]): Promise<string> {
    return new Promise((ok) => {
      const p = spawn("php", [...PHP, "bin/console", ...args], { cwd: path.join(ROOT, "backend"), env: { ...backendEnv(this.i), ...env } as NodeJS.ProcessEnv });
      let out = ""; p.stdout.on("data", (d) => (out += d)); p.stderr.on("data", (d) => (out += d)); p.on("close", () => ok(out.split("\n").filter((l) => !l.startsWith('{"message"')).join("\n")));
    });
  }
  // ── E-mails ────────────────────────────────────────────────────────────────
  async mails(): Promise<{ id: string; to: string; subject: string; attachments: number }[]> {
    this.lu = Date.now(); const j = (await (await fetch(`http://127.0.0.1:${mailPort(this.i)}/api/v1/messages?limit=500`)).json()) as { messages: Mail[] };
    return j.messages.map((m) => ({ id: m.ID, to: m.To[0].Address.split("@")[0], subject: m.Subject, attachments: m.Attachments }));
  }
  async mail(id: string): Promise<{ text: string; html: string; files: { name: string; data: Buffer }[] }> {
    const b = `http://127.0.0.1:${mailPort(this.i)}/api/v1/message/${id}`, d = (await (await fetch(b)).json()) as any;
    return { text: d.Text, html: d.HTML, files: await Promise.all((d.Attachments ?? []).map(async (a: any) => ({ name: a.FileName, data: Buffer.from(await (await fetch(`${b}/part/${a.PartID}`)).arrayBuffer()) }))) };
  }
  /** Rien n'a été envoyé ni mis en file, ni e-mail ni notification dans l'application. */
  async expectSilence() {
    const q = "SELECT (SELECT COUNT(*) FROM messenger_messages) file, (SELECT COUNT(*) FROM notification_event) notif, (SELECT COUNT(*) FROM outbound_notification) sortantes";
    expect((await this.sql(q))[0]).toEqual({ file: 0, notif: 0, sortantes: 0 });
    expect(await this.mails()).toEqual([]);
  }
  // ── Navigateur ─────────────────────────────────────────────────────────────
  async open(user: string | null, options: Record<string, unknown> = {}): Promise<Page> {
    const context = await this.browser.newContext({ ...(this.info.project.use as object), baseURL: this.url, ...options });
    // Un panneau encore en mouvement reçoit mal un clic sur une machine lente : les animations durent 1 ms.
    await context.addInitScript(() => { const s = new CSSStyleSheet(); s.replaceSync("*,*::before,*::after{transition-duration:1ms!important;transition-delay:0s!important;animation-duration:1ms!important;animation-delay:0s!important;animation-iteration-count:1!important}"); document.adoptedStyleSheets = [...document.adoptedStyleSheets, s]; });
    this.contexts.push(context);
    return this.tab(context, user ?? "visiteur");
  }
  async tab(context: BrowserContext, user: string): Promise<Page> {
    const page = await context.newPage(); patient(page); const live = { n: 0, last: Date.now() }; pending.set(page, live); const open = new Set<unknown>();
    page.on("framenavigated", (f) => { if (f === page.mainFrame()) live.last = Date.now(); });
    page.on("request", (q) => { if (q.url().includes("/api/")) { open.add(q); live.n = open.size; } });
    for (const e of ["requestfinished", "requestfailed"] as const) page.on(e as "requestfinished", (q) => { if (open.delete(q)) { live.n = open.size; live.last = Date.now(); } });
    const watch: Watch = { errors: [], bad: [], calls: new Map() };
    page.on("pageerror", (e) => watch.errors.push(e.message));
    page.on("response", (r) => { if (r.status() >= 400 && r.url().includes("/api/")) watch.bad.push(`${r.status()} ${r.request().method()} ${r.url().replace(this.url, "")}`); });
    page.on("response", (r) => { const m = r.request().method(), u = new URL(r.url()).pathname; if (r.ok() && /^(POST|PUT|PATCH|DELETE)$/.test(m) && u.startsWith("/api/") && !LECTURES.test(u)) this.ecrit = { at: r.request().timing().startTime, what: `${m} ${u.replace(/\d+/g, "{id}")}` }; });
    page.on("request", (r) => { if (r.url().includes("/api/")) { const k = `${r.method()} ${r.url().replace(this.url, "")}`; watch.calls.set(k, (watch.calls.get(k) ?? 0) + 1); } });
    this.pages.push({ user, page, watch });
    return page;
  }
  watch(page: Page): Watch { return this.pages.find((p) => p.page === page)!.watch; }
  /** Connexion par le vrai formulaire. */
  async login(page: Page, user: string, password = PASSWORD) {
    await page.goto("/login");
    await page.locator('input[type="email"]:visible').first().fill(`${user.toLowerCase()}@surgicalhub.test`);
    await page.locator('input[type="password"]:visible').first().fill(password);
    await page.getByRole("button", { name: /se connecter/i }).first().click();
  }
  async as(user: string, url?: string, options: Record<string, unknown> = {}): Promise<Page> {
    const page = await this.open(user, options);
    await this.login(page, user);
    const role = ({ Ada: "ADMIN", Manon: "MANAGER", Marc: "MANAGER", Anne: "SURGEON", Bruno: "SURGEON", Carla: "SURGEON", Denis: "SURGEON" } as Record<string, string>)[user] ?? "INSTRUMENTIST";
    await page.waitForURL(HOME[role], { timeout: 20_000 });
    if (url) await page.goto(url);
    return page;
  }
  async shot(page: Page, name: string) {
    const file = this.info.outputPath(`${name}.png`);
    await page.screenshot({ path: file, fullPage: true }); await this.info.attach(name, { path: file, contentType: "image/png" });
  }
  async close(failed: boolean) {
    for (const [n, { page, user }] of this.pages.entries()) if (!page.isClosed()) await this.shot(page, `${failed ? "echec" : "final"}-${n}-${user}`).catch(() => {});
    const problems = this.pages.flatMap(({ user, watch }) => [
      ...watch.errors.map((e) => `[${user}] erreur JavaScript : ${e}`),
      ...watch.bad.filter((b) => !/^401 /.test(b)).map((b) => `[${user}] réponse ${b}`),
      ...[...watch.calls].filter(([k, n]) => n > 15 && !this.allowed.some((r) => r.test(k))).map(([k, n]) => `[${user}] appel répété ${n} fois : ${k}`),
    ]).filter((p) => !this.allowed.some((r) => r.test(p)));
    for (const c of this.contexts) {

      await c.close().catch(() => {});
    }
    if (!failed) expect(problems, "aucune erreur JavaScript, réponse en erreur ni appel répété inattendu").toEqual([]);
  }
}

const test = base.extend<{ app: App }, { pool: mysql.Pool }>({
  pool: [async ({}, use, info) => { const p = mysql.createPool({ ...DB, database: dbName(info.parallelIndex + OFFSET), multipleStatements: true, connectionLimit: 3, dateStrings: true }); await use(p); await p.end(); }, { scope: "worker" }],
  app: async ({ browser, pool }, use, info) => {
    const app = new App(info.parallelIndex + OFFSET, pool, browser, info);
    await app.reset(); await use(app); const oubli = info.status === "passed" && !info.annotations.some((a) => a.type === "r:connu") ? app.nonControle : ""; await app.close(info.status !== info.expectedStatus);
    expect(oubli, "écriture de l'écran que le scénario n'a pas relue en base").toBe("");
  },
});

type Meta = { id: string; role: string; pre?: string; expected: string; tags?: string[]; timeout?: number };
const MODULES: Record<string, string> = {
  A: "Construction du planning", B: "Éditeur de construction", C: "Postes ponctuels", D: "Brouillons et persistance", E: "Conflits et règles métier", F: "Absences et remplacements",
  G: "Postes libres D-194", H: "Publication et planning publié", I: "Notifications et e-mails", J: "PDF et exports", K: "Rôles et permissions", L: "Régression générale", M: "Interface et ergonomie", N: "Vérifications prioritaires (PR #139)", P: "Encodage hors connexion (BL-142)", X: "Scénarios combinés",
};
const annotate = (m: Meta) => ({ annotation: Object.entries({ id: m.id, module: MODULES[m.id[0]], role: m.role, pre: m.pre ?? "Données de base de la recette", expected: m.expected }).map(([k, v]) => ({ type: `r:${k}`, description: v })), tag: (m.tags ?? []).map((t) => `@${t}`) });
/** Un scénario de recette = une ligne du rapport. */
export function scenario(m: Meta, title: string, fn: (app: App, info: TestInfo) => Promise<void>) {
  const connu = (CONNUS as Record<string, { ticket: string; signature: RegExp }>)[m.id];
  test(`${m.id} · ${title}`, annotate(m), async ({ app }, info) => {
    if (m.timeout) test.setTimeout(m.timeout);
    if (!connu) return fn(app, info);
    try { await fn(app, info); } catch (e) {
      const message = String((e as Error).message).replace(/\u001b\[[0-9;]*m/g, "");
      if (!connu.signature.test(message)) throw new Error(`Échec différent du défaut connu ${connu.ticket} : régression possible.\n${message}`);
      info.annotations.push({ type: "r:connu", description: connu.ticket }, { type: "r:constat", description: message }); return;
    }
    throw new Error(`Défaut connu ${connu.ticket} corrigé : retirer « ${m.id} » de CONNUS (lib/rapide.mjs).`);
  });
}
/** Scénario non exécuté : il reste dans le rapport avec sa justification. */
export function notRun(m: Meta & { reason: string; blocked?: boolean }, title: string) {
  const a = annotate(m); a.annotation.push({ type: m.blocked ? "r:blocked" : "r:reason", description: m.reason });
  test(`${m.id} · ${title}`, a, async () => { test.skip(true, m.reason); });
}
export const step = test.step.bind(test);

// ── Gestes communs ───────────────────────────────────────────────────────────
/** Champ de liste : par son nom accessible, sinon par le libellé affiché juste au-dessus (SearchableSelect n'a pas de nom accessible). */
export function combo(scope: Page | Locator, label: string | RegExp): Locator {
  return scope.getByRole("combobox", { name: label }).or(scope.locator("label").filter({ hasText: label }).locator("xpath=following-sibling::*//input")).first();
}
export async function choose(scope: Page | Locator, label: string | RegExp, option: string | RegExp) {
  const page = "page" in scope ? (scope as Locator).page() : (scope as Page);
  await combo(scope, label).click();
  const o = page.getByRole("option", { name: option }).first();
  await o.click();
  // La liste peut se repositionner pendant le clic (WebKit) : ouverte et sans choix, le geste est refait une fois.
  const taken = async () => !(await o.isVisible()) || (await o.getAttribute("aria-selected").catch(() => "true")) === "true";
  for (let i = 0; i < 20 && !(await taken()); i++) await page.waitForTimeout(100);
  if (!(await taken())) await o.click();
}
