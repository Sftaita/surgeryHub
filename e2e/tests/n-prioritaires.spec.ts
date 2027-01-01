// Vérifications prioritaires demandées avant la mise en production de la PR #139.
import { PASSWORD, expect, scenario, seed, step, type App } from "../lib/recette";
import { day, encode, mission, ready, saved, submit, tariffs, toToday, validate, approved } from "../lib/regression";
import { Editor, editor, missions } from "../lib/construction";
import { clearMail, pdfText, publish } from "../lib/publication";
import type { Page } from "@playwright/test";

const KEY = "surgicalhub.auth.v2", MON = "2027-03-01";
/** Appel fait depuis la page ouverte, avec la session de la personne (comme depuis la console du navigateur). */
const forge = (page: Page, method: string, url: string, body?: unknown, times = 1) => page.evaluate(async ([m, u, b, k, n]) => {
  const t = JSON.parse((localStorage.getItem(k as string) ?? sessionStorage.getItem(k as string))!).accessToken;
  return Promise.all(Array.from({ length: n as number }, async () => { const r = await fetch(u as string, { method: m as string, headers: { "Content-Type": "application/json", Authorization: `Bearer ${t}` }, body: b ? JSON.stringify(b) : undefined }); return { status: r.status, text: (await r.text()).slice(0, 300) }; }));
}, [method, url, body ?? null, KEY, times] as const);
const ok = async (app: App, method: string, url: string, body?: unknown) => { const r = await app.api("Manon", method, url, body); expect(r.status, `${url} ${JSON.stringify(r.body).slice(0, 300)}`).toBeLessThan(300); return r.body; };
const euros = (n: string) => new RegExp(n.replace(/^(\d)(\d{3}),/, "$1[\\s.]?$2,").replace(",", "[.,]"));
const versionId = (app: App) => app.one<number>("SELECT MAX(id) FROM planning_version");
const recaps = async (app: App) => (await app.mails()).filter((m) => /Planning du|déploi/i.test(m.subject)).map((m) => m.to).sort();

// ── Publication et concurrence ───────────────────────────────────────────────
scenario({ id: "N-01", role: "Deux managers", pre: "Le même brouillon ouvert sur deux ordinateurs", expected: "Les deux cliquent sur « Déployer » au même instant : une seule publication aboutit, l'autre reçoit un refus en français, chaque personne reçoit un seul e-mail.", timeout: 150_000 }, "Deux publications simultanées", async (app) => {
  app.allowed.push(/409 POST .*deploy/); const a = await editor(app); await a.generate(); const b = await new Editor(await app.as("Marc", "/app/m/planning/v2?tab=generate")).open(["2027-03"]).then((x) => x.reopen()); await b.save();
  const answer = (p: Page) => p.waitForResponse((r) => /v2\/deploy$/.test(r.url()) && r.request().method() === "POST", { timeout: 40_000 }).then((r) => r.status());
  const got = Promise.all([answer(a.page), answer(b.page)]); await Promise.all([a.button("Déployer le planning").click(), b.button("Déployer le planning").click()]); const codes = await got; expect([...codes].sort()).toEqual([200, 409]);
  const loser = codes[0] === 409 ? a.page : b.page; await expect(loser.getByText(/déjà publié|même moment/).first()).toBeVisible(); await app.worker();
  expect(await missions(app)).toHaveLength(12); expect(await app.sql("SELECT status FROM planning_version")).toEqual([{ status: "ACTIVE" }]); expect(await app.one("SELECT COUNT(*) FROM planning_deployment")).toBe(1); expect(await recaps(app)).toHaveLength(5); expect(new Set(await recaps(app)).size).toBe(5);
});
scenario({ id: "N-02", role: "Manager", pre: "Un brouillon", expected: "Cinq demandes de publication envoyées en parallèle : une seule est acceptée par le serveur ; rejouée après coup, la demande est encore refusée et aucun e-mail ne part.", timeout: 150_000 }, "Demande de publication répétée", async (app) => {
  app.allowed.push(/409 POST .*deploy/); const e = await editor(app); await e.generate(); const body = { planningVersionId: await versionId(app) };
  const r = await forge(e.page, "POST", "/api/planning/v2/deploy", body, 5); expect(r.map((x) => x.status).sort()).toEqual([200, 409, 409, 409, 409]); await app.worker(); expect(await recaps(app)).toHaveLength(5);
  await clearMail(app); const again = await forge(e.page, "POST", "/api/planning/v2/deploy", body, 3); expect(again.every((x) => x.status === 409 && x.text.includes("PLANNING_VERSION_NOT_DRAFT"))).toBe(true); await app.worker(); expect(await app.mails()).toEqual([]); expect(await app.one("SELECT COUNT(*) FROM planning_deployment")).toBe(1);
});
scenario({ id: "N-03", role: "Tous", pre: "Une version publiée puis archivée", expected: "Le serveur refuse de la remettre en service, même par un appel direct ; un chirurgien ou une instrumentiste ne peut pas publier du tout. Aucun e-mail.", timeout: 150_000 }, "Version archivée jamais réactivée", async (app) => {
  app.allowed.push(/40[39] POST .*deploy/); const e = await publish(app); const id = await versionId(app); await app.sql("UPDATE planning_version SET status='ARCHIVED' WHERE id=?", [id]); await clearMail(app); const before = await app.sql("SELECT id,status,instrumentist_id FROM mission ORDER BY id");
  expect((await forge(e.page, "POST", "/api/planning/v2/deploy", { planningVersionId: id }))[0]).toEqual({ status: 409, text: expect.stringContaining("PLANNING_VERSION_NOT_DRAFT") });
  for (const u of ["Anne", "Ines"]) { const p = await app.as(u); expect((await forge(p, "POST", "/api/planning/v2/deploy", { planningVersionId: id }))[0].status, u).toBe(403); }
  await app.worker(); expect(await app.one("SELECT status FROM planning_version WHERE id=?", [id])).toBe("ARCHIVED"); expect(await app.sql("SELECT id,status,instrumentist_id FROM mission ORDER BY id")).toEqual(before); expect(await app.mails()).toEqual([]);
});
scenario({ id: "N-04", role: "Manager", pre: "Planning publié sur deux sites", expected: "Sans la case retirée, chaque destinataire reçoit son PDF : les chirurgiens et instrumentistes du planning, et le manager. Chacun n'y trouve que ses propres missions ; personne d'autre ne reçoit rien." }, "Destinataires et contenu des PDF envoyés", async (app) => {
  const e = await editor(app); await e.generate(); await expect(e.page.getByText(/Envoyer les PDF/)).toHaveCount(0); await e.deploy(); await app.worker(); expect(await recaps(app)).toEqual(["anne", "bruno", "ines", "iris", "manon"]);
  const others: Record<string, string[]> = { anne: ["Bruno", "Iris"], bruno: ["Anne", "Ines"], ines: ["Bruno", "Iris"], iris: ["Anne", "Ines"], manon: [] };
  for (const m of (await app.mails()).filter((x) => /Planning du|déploi/i.test(x.subject))) await step(m.to, async () => { const f = (await app.mail(m.id)).files; expect(f).toHaveLength(1); const t = pdfText(f[0].data); expect(t).toMatch(m.to === "manon" ? /Anne[\s\S]*Bruno|Bruno[\s\S]*Anne/ : /Recette/); for (const n of others[m.to]) expect(t, `${m.to} ne voit pas ${n}`).not.toContain(`${n} Recette`); });
});

// ── Facturation et statistiques ──────────────────────────────────────────────
/*
 * Montants attendus, calculés à la main (forfait 300 € ; vis 25 € ; 50 € de l'heure) :
 *   Mission 1, Ines : 300 + 2 × 25 = 350 € ; 08:00–12:00 = 4 h × 50     = 200,00 €
 *   Mission 2, Iris : 300 + 3 × 25 = 375 € ; 08:00–11:30 = 3 h 30 × 50  = 175,00 €
 *   Mission 3, Ines : 300 + 1 × 25 = 325 € ; 08:00–10:15 = 2 h 15 × 50  = 112,50 €
 *   Recettes 1 050,00 € ; rémunérations 487,50 € (Ines 312,50, Iris 175,00) ; solde 562,50 €
 *   Note de crédit 50 € → net facturé 1 000,00 € ; paiement reçu 400 € → reste 600,00 €
 */
async function threeMissions(app: App) {
  await tariffs(app); const ids: number[] = [];
  for (const [inst, qty, to] of [["Ines", 2, "12:00"], ["Iris", 3, "11:30"], ["Ines", 1, "10:15"]] as const) { const id = await mission(app, { inst, day: -3 - ids.length }); await encode(app, id, inst, qty, "08:00", to); await submit(app, id, inst); await validate(app, id); await approved(app, id); await toToday(app, id); ids.push(id); }
  return ids;
}
async function documents(app: App) {
  const lines = (await app.sql<{ id: number }>("SELECT id FROM financial_calculation_line WHERE line_type LIKE 'FIRM%'")).map((l) => l.id);
  const inv = await ok(app, "POST", "/api/firm-invoices/drafts", { firmId: seed.firm, currency: "EUR", periodStart: day(-10), periodEnd: day(0), financialLineIds: lines }); await ok(app, "POST", `/api/firm-invoices/${inv.id}/generate`, {}); await ok(app, "POST", `/api/firm-invoices/${inv.id}/issue`, {});
  const [y, m] = day(0).split("-").map(Number), st: Record<string, number> = {};
  for (const n of ["Ines", "Iris"]) { const e = await ok(app, "GET", `/api/instrumentist-statements/eligible-lines?instrumentistId=${seed.users[n]}&year=${y}&month=${m}`); const s = await ok(app, "POST", "/api/instrumentist-statements/from-financial-calculations", { instrumentistId: seed.users[n], periodYear: y, periodMonth: m, year: y, month: m, currency: "EUR", selectedFinancialCalculationLineIds: e.lines.map((l: any) => l.id ?? l.financialLineId) }); st[n] = s.id; }
  return { invoice: inv.id as number, st };
}
scenario({ id: "N-05", role: "Manager", pre: "Trois missions aux montants calculés à la main : 1 050 € de recettes, 487,50 € de rémunérations", expected: "Tableau de bord, statistiques, facture, décomptes, exports et base donnent les mêmes montants ; recettes, rémunérations, solde, note de crédit et paiement restent distincts.", timeout: 240_000 }, "Montants calculés indépendamment", async (app) => {
  await threeMissions(app); const d = await documents(app); const p = await app.as("Manon", "/app/m/dashboard"); await ready(p);
  await step("Tableau de bord : 1 050 € de recettes, sans les rémunérations", async () => { const card = p.locator("main .MuiPaper-root").filter({ has: p.getByText("CA généré (EUR)", { exact: true }) }).last(); await expect(card).toContainText(euros("1050,00")); await expect(card).not.toContainText(/1[\s.]?537/); });
  await step("Facture : 1 050 €", async () => { await p.goto(`/app/m/billing/firm-invoices/${d.invoice}`); await ready(p); await expect(p.locator("main")).toContainText(euros("1050,00")); });
  await step("Décomptes : 312,50 € et 175 €", async () => { for (const [n, v] of [["Ines", "312,50"], ["Iris", "175,00"]]) { await p.goto(`/app/m/billing/statements/${d.st[n]}`); await ready(p); await expect(p.locator("main")).toContainText(euros(v)); await ok(app, "POST", `/api/instrumentist-statements/${d.st[n]}/issue`, {}); } });
  await step("Note de crédit de 50 € émise, paiement de 400 €", async () => {
    await p.goto(`/app/m/billing/firm-invoices/${d.invoice}`); await p.getByRole("button", { name: "+ Note de crédit" }).click(); await p.getByRole("combobox").filter({ hasText: /Ligne oubliée/ }).click(); await p.getByRole("option", { name: /Vis/ }).first().click(); await p.getByLabel("Description").fill("Deux vis non utilisées"); await p.getByLabel("Quantité").fill("2"); await p.getByLabel("Montant unitaire").fill("25"); await p.getByRole("button", { name: "Créer (brouillon)" }).click(); await expect(p.getByText("-50,00 €")).toBeVisible(); await p.getByRole("button", { name: "Émettre la correction" }).click(); await expect(p.getByText("Correction émise")).toBeVisible(); await p.getByRole("button", { name: "Retour au document" }).click();
    await p.getByLabel("Montant", { exact: true }).fill("400"); await p.getByRole("button", { name: "Enregistrer", exact: true }).click(); await expect(p.getByText("Paiement enregistré")).toBeVisible(); await expect(p.getByText("600,00 €").first()).toBeVisible();
  });
  await step("Statistiques : chaque montant à sa place", async () => {
    await p.goto("/app/m/finance/statistics"); await p.getByLabel("Du", { exact: true }).fill(day(-10)); await p.getByLabel("Au (exclusif)").fill(day(1)); await ready(p); const m = p.locator("main");
    for (const x of [/\+1[\s.]?050,00/, /−487,50/, /\+562,50/, /Brut facturé\s*\+?1[\s.]?050,00/, /Notes de crédit \(factures\)\s*[−-]?50,00/, /Net facturé aux firmes\s*\+1[\s.]?000,00/, /Restant à recevoir des firmes\s*600,00/, /Restant à payer aux instrumentistes\s*487,50/]) await expect.soft(m).toContainText(x);
    await app.shot(p, "statistiques"); const w = p.waitForEvent("download"); await p.getByRole("button", { name: "Exporter en PDF" }).click(); const t = pdfText((await saved(await w)).data).replace(/[\u00a0\u202f]/g, " "); for (const x of [/1[ .]?050,00/, /487,50/, /562,50/]) expect.soft(t).toMatch(x);
    await p.getByRole("tab", { name: "Par instrumentiste", exact: true }).click(); await ready(p); await expect.soft(m).toContainText(/312,50/); await expect.soft(m).toContainText(/175,00/);
  });
  await step("Export du travail firmes : six lignes, 1 050 €, plus rien à facturer", async () => { await p.goto("/app/m/billing/firm-invoices"); await ready(p); await p.getByRole("checkbox", { name: "Tout sélectionner" }).check(); const w = p.waitForEvent("download", { timeout: 30_000 }); await p.getByRole("button", { name: "Exporter PDF" }).click(); const t = pdfText((await saved(await w)).data).replace(/[\u00a0\u202f]/g, " "); const lines = [...t.matchAll(/Déjà facturé (\d+),(\d\d) €/g)].map((x) => Number(`${x[1]}.${x[2]}`)); expect(lines).toHaveLength(6); expect(lines.reduce((a, b) => a + b, 0)).toBe(1050); expect(t).toMatch(/TOTAL FACTURABLE\s*0,00/); });
  expect(await app.sql("SELECT (SELECT SUM(total_amount) FROM financial_calculation_line WHERE line_type LIKE 'FIRM%') f, (SELECT SUM(total_amount) FROM financial_calculation_line WHERE line_type NOT LIKE 'FIRM%') i, (SELECT total_amount FROM firm_invoice WHERE id=?) v", [d.invoice])).toEqual([{ f: "1050.00", i: "487.50", v: "1050.00" }]);
});
scenario({ id: "N-06", role: "Tous", pre: "Une facture, un décompte et une note de crédit existent", expected: "Manager et administrateur obtiennent les documents ; chirurgien, instrumentiste (même pour son propre décompte) et visiteur sont refusés, y compris par l'adresse directe. Aucun montant ne fuite.", timeout: 240_000 }, "Documents financiers selon le rôle", async (app) => {
  await threeMissions(app); const d = await documents(app); const line = await app.one<number>("SELECT id FROM firm_invoice_line WHERE invoice_id=? LIMIT 1", [d.invoice]).catch(() => null);
  const c = await ok(app, "POST", `/api/firm-invoices/${d.invoice}/corrections`, { type: "CREDIT_NOTE", reason: "Recette", lines: [{ originalLineId: line, description: "Vis", quantity: "1", unitPrice: "25.00" }] }).catch(() => null); const month = day(0).slice(0, 7);
  const urls: [string, string, unknown?][] = [["GET", `/api/firm-invoices/${d.invoice}/pdf`], ["GET", `/api/firm-invoices/${d.invoice}`], ["GET", `/api/instrumentist-statements/${d.st.Ines}/pdf`], ["GET", `/api/instrumentist-statements/${d.st.Ines}`], ["GET", `/api/manager/instrumentist-hours/export?month=${month}`], ["GET", `/api/manager/instrumentists/${seed.users.Ines}/hours/export?month=${month}`], ["GET", `/api/financial-statistics/export?view=overview&from=${day(-10)}&to=${day(1)}`], ["GET", `/api/financial-statistics/overview?from=${day(-10)}&to=${day(1)}`]];
  if (c?.id) urls.push(["GET", `/api/firm-invoices/corrections/${c.id}/pdf`]);
  for (const u of ["Manon", "Ada"]) { const p = await app.as(u); for (const [m, url] of urls) expect.soft((await forge(p, m, url))[0].status, `${u} ${url}`).toBe(200); }
  app.allowed.push(/réponse 40[134] GET/, /réponse 403 POST/);
  for (const u of ["Anne", "Ines"]) { const p = await app.as(u); for (const [m, url] of urls) { const r = (await forge(p, m, url))[0]; expect(r.status, `${u} ${url}`).toBe(403); expect(r.text).not.toMatch(/%PDF|\d+\.\d\d/); } expect((await forge(p, "POST", "/api/firm-billing/worklist/export", { from: day(-10), to: day(1), format: "pdf", keys: ["x"] }))[0].status).toBe(403); }
  const v = await app.open(null); for (const [, url] of urls) { const r = await v.goto(url); expect(r!.status(), `sans session ${url}`).toBe(401); }
});

// ── Comptes ──────────────────────────────────────────────────────────────────
scenario({ id: "N-07", role: "Administrateur", expected: "Un compte se crée pour chacun des trois rôles proposés, avec et sans téléphone ; le téléphone est enregistré tel quel, ou absent ; un numéro incomplet est refusé à l'écran.", timeout: 300_000 }, "Créer chaque rôle avec et sans téléphone", async (app) => {
  const a = await app.as("Ada", "/app/admin/users"); let n = 0;
  const fill = async (role: string, phone: string | null) => { const mail = `nouveau${++n}@surgicalhub.test`; await a.getByRole("button", { name: "Créer un utilisateur" }).click(); const d = a.getByRole("dialog"); await d.getByLabel(/^Prénom/).fill("Nouveau"); await d.getByLabel(/^Nom/).fill(`Compte${n}`); await d.getByLabel(/^Email/).fill(mail); await d.getByLabel(role, { exact: true }).check(); if (phone) { await d.getByLabel(/Téléphone/).press("End"); await d.getByLabel(/Téléphone/).pressSequentially(phone); } await d.getByLabel("Alpha").check(); await d.getByRole("button", { name: /^(Créer|Inviter)/ }).click(); return { d, mail }; };
  for (const role of ["Instrumentiste", "Chirurgien", "Manager"]) for (const phone of [null, "470112233"]) await step(`${role} ${phone ? "avec" : "sans"} téléphone`, async () => { const { d, mail } = await fill(role, phone); await expect.poll(() => app.one("SELECT COUNT(*) FROM user WHERE email=?", [mail])).toBe(1); await expect(d).toHaveCount(0); expect((await app.one<string | null>("SELECT phone FROM user WHERE email=?", [mail])) || null).toBe(phone && `+32${phone}`); });
  await step("Numéro incomplet refusé", async () => { const { d, mail } = await fill("Chirurgien", "47"); await expect(d.getByText("Numéro invalide")).toBeVisible(); expect(await app.one("SELECT COUNT(*) FROM user WHERE email=?", [mail])).toBe(0); });
  await app.worker(); expect((await app.mails()).filter((m) => m.to.startsWith("nouveau"))).toHaveLength(6);
});
scenario({ id: "N-08", role: "Administrateur, manager", expected: "Une adresse déjà utilisée, même écrite en majuscules, est refusée en français ; aucun compte en double, aucun e-mail.", timeout: 150_000 }, "Adresse e-mail déjà utilisée", async (app) => {
  app.allowed.push(/réponse 4(09|22) POST/); const a = await app.as("Ada", "/app/admin/users");
  for (const mail of ["ines@surgicalhub.test", "INES@Surgicalhub.test"]) { await a.reload(); await a.getByRole("button", { name: "Créer un utilisateur" }).click(); const d = a.getByRole("dialog"); await d.getByLabel(/^Prénom/).fill("Double"); await d.getByLabel(/^Nom/).fill("Compte"); await d.getByLabel(/^Email/).fill(mail); await d.getByLabel("Chirurgien", { exact: true }).check(); await d.getByLabel("Alpha").check(); await d.getByRole("button", { name: /^(Créer|Inviter)/ }).click(); await expect(d.getByRole("alert")).toContainText(/déjà/); await expect(d.getByText(/status code|already/i)).toHaveCount(0); }
  expect(await app.one("SELECT COUNT(*) FROM user WHERE LOWER(email)='ines@surgicalhub.test'")).toBe(1); await app.worker(); expect(await app.mails()).toEqual([]);
});
scenario({ id: "N-09", role: "Compte suspendu, administrateur", expected: "La suspension ferme les sessions ouvertes sur tous les appareils. Le bon mot de passe affiche le message de suspension ; un mauvais mot de passe ou une adresse inconnue garde le message générique. Réactivée, la personne se reconnecte ; ses anciennes sessions restent fermées.", tags: ["cross", "mobile"], timeout: 180_000 }, "Suspension et réactivation d'un compte", async (app) => {
  const desk = await app.as("Iris", "/app/i/offers"), phone = await app.as("Iris", "/app/i/planning"); await ready(desk); await ready(phone); const old = await desk.evaluate((k) => localStorage.getItem(k) ?? sessionStorage.getItem(k), KEY); await app.api("Ada", "POST", `/api/admin/users/${seed.users.Iris}/suspend`, {}); expect(await app.one("SELECT active FROM user WHERE id=?", [seed.users.Iris])).toBe(0);
  await step("Sessions ouvertes fermées", async () => { for (const p of [desk, phone]) { await p.reload(); await expect(p).toHaveURL(/\/login/, { timeout: 20_000 }); } const r = JSON.parse(old!); expect((await desk.request.get("/api/me", { headers: { Authorization: `Bearer ${r.accessToken}` } })).status()).toBe(401); expect((await desk.request.post("/api/auth/refresh", { data: { refresh_token: r.refreshToken } })).status()).toBe(401); });
  const message = /Votre compte est actuellement suspendu\. Veuillez contacter votre administrateur pour obtenir davantage d'informations\./;
  await step("Bon mot de passe", async () => { await app.login(desk, "Iris"); await expect(desk.getByText(message)).toBeVisible(); await expect(desk).toHaveURL(/login/); await app.shot(desk, "compte-suspendu"); });
  await step("Mauvais mot de passe, adresse inconnue", async () => { for (const [u, pw] of [["Iris", "mauvais"], ["Inconnue", PASSWORD]]) { await app.login(desk, u, pw); await expect(desk.getByText("Email ou mot de passe incorrect.")).toBeVisible(); await expect(desk.getByText(/suspendu/)).toHaveCount(0); } });
  await step("Réactivation", async () => { await app.api("Ada", "POST", `/api/admin/users/${seed.users.Iris}/activate`, {}); expect(await app.one("SELECT active FROM user WHERE id=?", [seed.users.Iris])).toBe(1); await phone.reload(); await expect(phone).toHaveURL(/\/login/); await app.login(desk, "Iris"); await expect(desk).toHaveURL(/\/app\/i/); });
});

// ── Protection des données saisies ───────────────────────────────────────────
const edited = async (app: App) => { const e = await editor(app); await e.select(e.row(MON)); await e.time(0, "09:00"); await expect(e.row(MON)).toContainText("09:00–13:00"); return e; };
scenario({ id: "N-10", role: "Manager", pre: "Une modification non enregistrée", expected: "Fermer l'onglet demande confirmation ; refuser garde l'onglet ouvert et la modification.", tags: ["cross"] }, "Fermer l'onglet avec des modifications", async (app) => {
  const e = await edited(app); let type = ""; e.page.on("dialog", (d) => { type = d.type(); void d.dismiss(); }); await e.page.close({ runBeforeUnload: true }); await expect.poll(() => type).toBe("beforeunload"); expect(e.page.isClosed()).toBe(false); await expect(e.row(MON)).toContainText("09:00–13:00");
});
scenario({ id: "N-11", role: "Manager", pre: "Une modification non enregistrée", expected: "« Se déconnecter » demande confirmation : rester garde la session et la modification ; confirmer déconnecte sans seconde question." }, "Se déconnecter avec des modifications", async (app) => {
  const e = await edited(app), p = e.page; const out = async () => { await p.locator("#account-menu-button").click(); await p.getByRole("menuitem", { name: "Se déconnecter" }).click(); await expect(p.getByText("Quitter sans enregistrer ?")).toBeVisible(); };
  await out(); await p.getByRole("button", { name: "Continuer l'édition" }).click(); await expect(p.getByText("Quitter sans enregistrer ?")).toHaveCount(0); await expect(e.row(MON)).toContainText("09:00–13:00"); await e.generate(); expect((await missions(app, "DATE(m.start_at)='2027-03-01'"))[0].s).toBe("09:00");
  await e.select(e.row(MON)); await e.time(0, "10:00"); await out(); await p.getByRole("button", { name: "Quitter", exact: true }).click(); await expect(p).toHaveURL(/login/); await expect(p.getByText("Quitter sans enregistrer ?")).toHaveCount(0); await p.goto("/app/m/dashboard"); await expect(p).toHaveURL(/login/);
});
scenario({ id: "N-12", role: "Manager", pre: "Une modification non enregistrée", expected: "Le bouton Retour du navigateur demande confirmation ; rester conserve la modification, confirmer quitte l'écran." }, "Bouton Retour avec des modifications", async (app) => {
  const p = await app.as("Manon", "/app/m/dashboard"); await ready(p); await p.goto("/app/m/planning/v2?tab=generate"); const e = new Editor(p); await e.open(["2027-03"]); await e.preview();
  // Écran précédent dans l'application : lien du menu, puis retour à la construction.
  await p.getByRole("link", { name: /Missions/ }).or(p.getByRole("button", { name: /^Missions$/ })).first().click(); await ready(p); await p.goBack(); await e.open(["2027-03"]); await e.preview(); await p.evaluate(() => history.pushState(history.state, "", location.href));
  await e.select(e.row(MON)); await e.time(0, "09:00"); await p.getByRole("link", { name: /Missions/ }).or(p.getByRole("button", { name: /^Missions$/ })).first().click(); await expect(p.getByText("Quitter sans enregistrer ?")).toBeVisible(); await p.getByRole("button", { name: "Continuer l'édition" }).click(); await expect(e.row(MON)).toContainText("09:00–13:00");
  await p.getByRole("link", { name: /Missions/ }).or(p.getByRole("button", { name: /^Missions$/ })).first().click(); await p.getByRole("button", { name: "Quitter", exact: true }).click(); await expect(p).toHaveURL(/\/app\/m\/missions/);
});
scenario({ id: "N-13", role: "Manager", pre: "Brouillon ouvert, une modification non enregistrée, session fermée entre-temps", expected: "L'enregistrement est refusé sans rien écrire ; après reconnexion, le brouillon enregistré est intact." }, "Session perdue pendant la saisie", async (app) => {
  const e = await editor(app); await e.generate(); await e.select(e.row(MON)); await e.time(0, "09:00"); await e.save(); await e.select(e.row(MON)); await e.time(0, "10:00"); app.allowed.push(/réponse 40[13]/); await app.sql("DELETE FROM refresh_tokens"); await app.sql("UPDATE user SET active=0 WHERE id=?", [seed.users.Manon]);
  await e.button("Enregistrer les modifications").click(); await expect(e.page).toHaveURL(/login/, { timeout: 20_000 }); expect((await missions(app, "DATE(m.start_at)='2027-03-01'"))[0].s).toBe("09:00");
  await app.sql("UPDATE user SET active=1 WHERE id=?", [seed.users.Manon]); await app.login(e.page, "Manon"); await expect(e.page).toHaveURL(/\/app\/m/); await e.open(["2027-03"]); await e.reopen(); await expect(e.row(MON)).toContainText("09:00–13:00");
});


// ── Encodage et coupure de réseau (BL-142) ───────────────────────────────────
async function cut(app: App, visited = false) {
  const id = await mission(app, { inst: "Ines", day: -1 }); await encode(app, id); const p = await app.as("Ines", `/app/i/missions/${id}/encoding`); await ready(p); const plus = p.getByRole("button", { name: "Augmenter la quantité de Vis de recette" });
  if (!(await plus.isVisible())) await p.getByRole("button", { name: /Prothèse totale de genou/ }).first().click(); await expect(plus).toBeVisible(); if (visited) { await p.getByRole("button", { name: "Retour" }).first().click(); await ready(p); await p.goBack(); if (!(await plus.isVisible())) await p.getByRole("button", { name: /Prothèse totale de genou/ }).first().click(); await expect(plus).toBeVisible(); } await p.context().setOffline(true); await plus.click(); await p.waitForTimeout(1500); expect(await app.one("SELECT quantity FROM material_line")).toBe("2.00"); return p;
}
scenario({ id: "N-14", role: "Instrumentiste", pre: "Réseau coupé pendant l'encodage, page laissée ouverte", expected: "Au retour du réseau, la saisie part toute seule, une seule fois.", tags: ["mobile"] }, "Encodage : coupure puis retour du réseau", async (app) => {
  const p = await cut(app); await p.context().setOffline(false); await expect.poll(() => app.one("SELECT quantity FROM material_line"), { timeout: 20_000 }).toBe("3.00"); await p.waitForTimeout(1500); expect(await app.one("SELECT quantity FROM material_line")).toBe("3.00");
});
scenario({ id: "N-15", role: "Instrumentiste", pre: "Réseau coupé pendant l'encodage, page rechargée ou fermée avant le retour", expected: "La personne est prévenue avant de perdre une saisie non envoyée.", tags: ["mobile"] }, "Encodage : coupure puis page fermée", async (app) => {
  const p = await cut(app); let asked = ""; p.on("dialog", (d) => { asked = d.type(); void d.accept(); }); await p.close({ runBeforeUnload: true }); await new Promise((r) => setTimeout(r, 1500)); expect(asked, "avertissement du navigateur").toBe("beforeunload");
});
scenario({ id: "N-20", role: "Instrumentiste", pre: "Réseau coupé, une saisie en attente", expected: "La déconnexion demande confirmation. Confirmée, la saisie est abandonnée : rien ne part sous le compte suivant sur le même téléphone.", tags: ["mobile"] }, "Encodage : déconnexion avec une saisie en attente", async (app) => {
  const p = await cut(app, true); await expect(p.getByText(/Hors connexion : 1 saisie n'est pas encore enregistrée/)).toBeVisible(); await expect(p.getByText(/Enregistré à/)).toHaveCount(0);
  const out = async () => { const menu = p.getByRole("button", { name: "Compte" }), side = p.getByRole("button", { name: "Se déconnecter" }).first(); await expect(menu.or(side).first()).toBeVisible(); if (await menu.isVisible()) { await menu.click(); await p.getByText("Se déconnecter", { exact: true }).first().click(); } else await side.click(); }; await p.getByRole("button", { name: "Retour" }).first().click(); await p.getByRole("button", { name: "Quitter quand même" }).click(); await expect(p).not.toHaveURL(/encoding/); await expect(p.getByText(/Hors connexion : 1 saisie/)).toBeVisible();
  await out(); const d = p.getByRole("dialog").filter({ hasText: "Se déconnecter maintenant ?" }); await expect(d).toContainText("Elle sera perdue"); await d.getByRole("button", { name: "Rester connecté" }).click(); await expect(d).toHaveCount(0); await expect(p.getByText(/Hors connexion : 1 saisie/)).toBeVisible();
  await out(); await d.getByRole("button", { name: "Se déconnecter" }).click(); await expect(p).toHaveURL(/\/login/); await p.context().setOffline(false); await app.login(p, "Iris"); await expect(p).toHaveURL(/\/app\/i/); await p.waitForTimeout(2000); expect(await app.one("SELECT quantity FROM material_line")).toBe("2.00");
});
scenario({ id: "N-22", role: "Instrumentiste", pre: "Réseau coupé, une saisie en attente, l'écran suivant n'a jamais été ouvert", expected: "Quitter l'encodage demande confirmation. Même en quittant, l'application ne se recharge pas : au retour du réseau, la saisie part une seule fois.", tags: ["mobile"] }, "Encodage : quitter l'écran sans réseau", async (app) => {
  const p = await cut(app); await p.evaluate(() => { (window as any).__vivante = true; }); app.allowed.push(/dynamically imported module|preload|Failed to fetch/i); const back = () => p.getByRole("button", { name: "Retour" }).first().click(); await back(); await expect(p.getByRole("dialog")).toContainText("Restez ici jusqu'au retour du réseau"); await p.getByRole("button", { name: "Rester" }).click(); await expect(p).toHaveURL(/encoding/);
  await back(); await p.getByRole("button", { name: "Quitter quand même" }).click(); await p.waitForTimeout(1500); expect(await p.evaluate(() => (window as any).__vivante), "application non rechargée").toBe(true); expect(await app.one("SELECT quantity FROM material_line")).toBe("2.00");
  await p.context().setOffline(false); await expect.poll(() => app.one("SELECT quantity FROM material_line"), { timeout: 20_000 }).toBe("3.00"); await p.waitForTimeout(1500); expect(await app.one("SELECT quantity FROM material_line")).toBe("3.00");
});
scenario({ id: "N-21", role: "Instrumentiste", pre: "Le réseau répond au téléphone, mais la demande n'aboutit pas", expected: "La saisie est annoncée non confirmée, l'écran reprend la valeur du serveur, et rien n'est renvoyé tout seul.", tags: ["mobile"] }, "Encodage : réseau instable", async (app) => {
  const id = await mission(app, { inst: "Ines", day: -1 }); await encode(app, id); const p = await app.as("Ines", `/app/i/missions/${id}/encoding`); await ready(p); const plus = p.getByRole("button", { name: "Augmenter la quantité de Vis de recette" }); if (!(await plus.isVisible())) await p.getByRole("button", { name: /Prothèse totale de genou/ }).first().click(); await expect(plus).toBeVisible();
  let tries = 0; await p.route("**/material-lines/**", (r) => { if (r.request().method() !== "PATCH") return r.continue(); tries++; return r.abort("connectionreset"); }); await plus.click();
  await expect(p.getByTestId("pending-writes-notice")).toContainText("1 saisie n'est pas confirmée"); await expect(p.getByText("Network Error")).toHaveCount(0); await p.waitForTimeout(3000); expect(tries).toBe(1); expect(await app.one("SELECT quantity FROM material_line")).toBe("2.00");
  await p.getByTestId("pending-writes-notice").getByRole("button").click(); await expect(p.getByTestId("pending-writes-notice")).toHaveCount(0);
});
