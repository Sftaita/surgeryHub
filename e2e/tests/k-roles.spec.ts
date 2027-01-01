import { PASSWORD, expect, scenario, seed, step, type App } from "../lib/recette";
import { billable, day, encode, mission, ready, status, submit, tariffs } from "../lib/regression";
import type { Page } from "@playwright/test";

const KEY = "surgicalhub.auth.v2";
const path = (p: Page) => new URL(p.url()).pathname;
const M = ["dashboard", "missions", "missions/new", "missions/requests", "journal", "instrumentists", "surgeons", "hospitals", "firms", "intervention-types", "catalogue", "catalogue/prestations", "catalogue/requests", "billing/encodings", "billing/hours", "billing/firm-invoices", "billing/statements", "finance/statistics", "planning/v2", "planning/living", "planning/absences"].map((x) => `/app/m/${x}`);
const S = ["", "/planning", "/planning/salles-disponibles", "/activity", "/requests", "/mission-requests/new", "/absences", "/profile"].map((x) => `/app/s${x}`);
const I = ["today", "offers", "my-missions", "hours", "planning", "absences", "missions/declare", "profile"].map((x) => `/app/i/${x}`);
const ADM = ["users", "sites", "invitations", "audit", "outbound-notifications"].map((x) => `/app/admin/${x}`);
/** Chaque adresse interdite ramène à l'écran attendu, sans aucun appel refusé derrière. */
async function closed(page: Page, urls: string[], landing: string) {
  for (const u of urls) { await page.goto(u); await expect.poll(() => path(page), { message: u }).toBe(landing); }
}
/** Appel fait depuis la page, avec le jeton de l'utilisateur connecté (comme depuis la console du navigateur). */
const forge = (page: Page, method: string, url: string, body?: unknown) => page.evaluate(async ([m, u, b, k]) => {
  const t = JSON.parse(localStorage.getItem(k as string)!).accessToken;
  return (await fetch(u as string, { method: m as string, headers: { "Content-Type": "application/json", Authorization: `Bearer ${t}` }, body: b ? JSON.stringify(b) : undefined })).status;
}, [method, url, body ?? null, KEY] as const);
async function form(page: Page, email: string, password: string) {
  await page.locator('input[type="email"]:visible').fill(email); await page.locator('input[type="password"]:visible').fill(password); await page.getByRole("button", { name: /se connecter/i }).click();
}

scenario({ id: "K-01", role: "Tous", expected: "Chaque rôle voit son menu et lui seul ; « Administration » n'apparaît que pour l'administrateur.", tags: ["cross"] }, "Menus visibles selon le rôle", async (app) => {
  const manager = ["Dashboard", "Missions", "Instrumentistes", "Chirurgiens", "Établissements", "Notifications", "Journal d'activité", "Firmes", "Prestations", "Demandes", "Construire", "Absences", "Suivi des encodages", "Heures instrumentistes", "Factures Firmes", "Décomptes", "Statistiques"];
  const admin = ["Utilisateurs", "Sites", "Invitations", "Audit", "Historique des notifications"];
  const links = async (u: string) => { const p = await app.as(u); await expect(p.locator("#manager-nav").getByRole("link").first()).toBeVisible(); await ready(p); return p.locator("#manager-nav").getByRole("link").allInnerTexts(); };
  expect(await links("Manon")).toEqual(manager); expect(await links("Ada")).toEqual([...manager, ...admin]);
  const tabs = async (u: string) => { const p = await app.as(u); await expect(p.getByRole("navigation").first().getByRole("button").first()).toBeVisible(); await ready(p); return (await p.getByRole("navigation").first().getByRole("button").allInnerTexts()).map((t) => t.trim()); };
  expect(await tabs("Ines")).toEqual(["Aujourd'hui", "Planning", "Offres", "Mes heures", "Absences"]); expect(await tabs("Anne")).toEqual(["Accueil", "Planning", "Absences", "Activité", "Plus"]);
});
scenario({ id: "K-02", role: "Instrumentiste", expected: "Toutes les pages manager, chirurgien et admin sont fermées : retour à « Aujourd'hui » ou « Accès refusé ».", timeout: 180_000 }, "Instrumentiste : accès direct par adresse", async (app) => {
  app.allowed.push(/^GET /); // une page rechargée par adresse testée
  const p = await app.as("Ines"); await closed(p, [...M, "/app/m/missions/1", "/app/m/billing/firm-invoices/1", "/app/m/billing/statements/1", ...S], "/app/i/today"); await closed(p, ADM, "/app/forbidden"); await expect(p.getByText("Accès refusé")).toBeVisible();
});
scenario({ id: "K-03", role: "Chirurgien", expected: "Toutes les pages manager, instrumentiste et admin sont fermées : retour à l'accueil chirurgien ou « Accès refusé ».", timeout: 180_000 }, "Chirurgien : accès direct par adresse", async (app) => {
  app.allowed.push(/^GET /); // une page rechargée par adresse testée
  const p = await app.as("Anne"); await closed(p, [...M, "/app/m/missions/1", "/app/m/billing/firm-invoices/1", "/app/m/billing/statements/1", ...I], "/app/s"); await closed(p, ADM, "/app/forbidden");
});
scenario({ id: "K-04", role: "Manager", expected: "Pages d'administration refusées, espaces mobiles ramenés au tableau de bord ; toutes les pages manager s'ouvrent.", timeout: 240_000 }, "Manager : accès direct par adresse", async (app) => {
  app.allowed.push(/^GET /); // une page rechargée par adresse testée
  const p = await app.as("Manon"); await closed(p, ADM, "/app/forbidden"); await closed(p, [...I, ...S], "/app/m/dashboard");
  for (const u of M) { await p.goto(u); await ready(p); expect(path(p), u).toBe(u); await expect(p.locator("main").getByRole("heading").first(), u).toBeVisible(); }
});
scenario({ id: "K-05", role: "Administrateur", expected: "Les pages d'administration et les pages manager s'ouvrent ; les espaces mobiles ramènent au tableau de bord." }, "Administrateur : accès direct par adresse", async (app) => {
  app.allowed.push(/^GET /); // une page rechargée par adresse testée
  const p = await app.as("Ada"); for (const u of [...ADM, "/app/m/missions", "/app/m/planning/v2", "/app/m/billing/firm-invoices", "/app/m/finance/statistics"]) { await p.goto(u); await ready(p); expect(path(p), u).toBe(u); await expect(p.locator("main").getByRole("heading").first(), u).toBeVisible(); }
  await closed(p, ["/app/i/today", "/app/s"], "/app/m/dashboard");
});
scenario({ id: "K-06", role: "Visiteur", expected: "Sans connexion, toute adresse de l'application ramène à la page de connexion et aucun appel protégé ne répond." }, "Visiteur non connecté", async (app) => {
  const p = await app.open(null); await closed(p, ["/app", "/app/m/missions", "/app/admin/users", "/app/i/today", "/app/s", "/app/s/missions/1", "/app/m/billing/firm-invoices/1"], "/login");
  for (const u of ["/api/missions", "/api/me", "/api/surgeons", "/api/firm-invoices", "/api/admin/users"]) expect((await p.request.get(u)).status(), u).toBe(401);
});
scenario({ id: "K-07", role: "Visiteur", expected: "Après connexion, la mission demandée au départ s'ouvre." }, "Lien profond avant connexion", async (app) => {
  const id = await mission(app, { inst: "Ines" }); const p = await app.open("Manon"); await p.goto(`/app/m/missions?mission=${id}`); await expect(p).toHaveURL(/\/login/);
  await form(p, "manon@surgicalhub.test", PASSWORD); await expect(p.getByTestId("mission-drawer")).toContainText(`Mission #${id}`); await expect(p).toHaveURL(new RegExp(`mission=${id}`));
});
scenario({ id: "K-08", role: "Chirurgien", pre: "Mission d'Anne à Alpha", expected: "Bruno, affilié au même site, ne voit ni la mission ni son encodage, dans la liste comme par l'adresse directe." }, "Mission d'un autre chirurgien", async (app) => {
  const id = await mission(app, { inst: "Ines", day: 2 }), old = await mission(app, { inst: "Ines", day: -2 }); await encode(app, old);
  const own = await app.as("Anne", `/app/s/missions/${id}`); await expect(own.getByText(`Mission #${id}`)).toBeVisible();
  app.allowed.push(/^\[Bruno\] réponse 403 GET \/api\/missions\//); const p = await app.as("Bruno", `/app/s/planning?view=month&date=${day(2)}`); await ready(p);
  await expect(p.getByText("Ines Recette")).toHaveCount(0);
  for (const u of [`/app/s/missions/${id}`, `/app/s/missions/${old}/encoding`]) { await p.goto(u); await expect(p.getByText(/Mission introuvable|n'est pas disponible|Accès refusé/).first()).toBeVisible({ timeout: 25_000 }); for (const t of ["Ines Recette", "Anne Recette", "Prothèse"]) await expect(p.getByText(t)).toHaveCount(0); }
});
scenario({ id: "K-09", role: "Instrumentiste", pre: "Mission attribuée à Ines à Alpha", expected: "Iris, affiliée au même site, ne peut ni lire ni encoder la mission d'Ines, même par l'adresse directe." }, "Mission d'une autre instrumentiste", async (app) => {
  const id = await mission(app, { inst: "Ines", day: -1 }); await encode(app, id); app.allowed.push(/^\[Iris\] réponse 403 GET \/api\/missions\//); const p = await app.as("Iris", "/app/i/my-missions"); await ready(p); await expect(p.getByText("Anne Recette")).toHaveCount(0);
  for (const u of [`/app/i/missions/${id}`, `/app/i/missions/${id}/encoding`]) { await p.goto(u); await expect(p.getByText(/Mission introuvable|403|droits|pas accès/i).first()).toBeVisible({ timeout: 25_000 }); await expect(p.getByText("Anne Recette")).toHaveCount(0); }
});
scenario({ id: "K-10", role: "Instrumentiste", pre: "Une mission au pool à Alpha", expected: "Ilan (Beta) et Ivan (aucun site) ne voient pas l'offre d'Alpha, ni dans la liste ni par l'adresse directe ; Iris (Alpha) la voit." }, "Offre d'un autre site", async (app) => {
  const id = await mission(app, { mode: "POOL", day: 12 }); const iris = await app.as("Iris", "/app/i/offers"); await expect(iris.getByRole("button", { name: "Prendre la mission" })).toHaveCount(1);
  app.allowed.push(/réponse 403 GET \/api\/missions\//);
  for (const u of ["Ilan", "Ivan"]) { const p = await app.as(u, "/app/i/offers"); await expect(p.getByText("Aucune offre disponible")).toBeVisible(); await p.goto(`/app/i/missions/${id}`); await expect(p.getByText("Mission introuvable")).toBeVisible({ timeout: 25_000 }); }
});
scenario({ id: "K-11", role: "Instrumentiste", pre: "Demande personnelle envoyée à Ines", expected: "Seule Ines voit la demande ; Iris ne la voit pas et ne peut pas la prendre." }, "Demande personnelle invisible aux autres", async (app) => {
  const id = await mission(app, { mode: "TARGETED", inst: "Ines", day: 12 }); const a = await app.as("Ines", "/app/i/offers"); await expect(a.getByRole("button", { name: "Accepter la mission" })).toBeVisible();
  app.allowed.push(/^\[Iris\] réponse 403/); const p = await app.as("Iris", "/app/i/offers"); await expect(p.getByText("Aucune offre disponible")).toBeVisible(); await p.goto(`/app/i/missions/${id}`); await expect(p.getByText("Mission introuvable")).toBeVisible({ timeout: 25_000 });
  expect(await forge(p, "POST", `/api/missions/${id}/claim`)).toBe(403); expect(await status(app, id)).toBe("OPEN");
});
scenario({ id: "K-12", role: "Tous", expected: "Un message clair en français ; aucune page blanche." }, "Mission inexistante ou identifiant invalide", async (app) => {
  app.allowed.push(/réponse 404 GET \/api\/missions\/999999/); const m = await app.as("Manon", "/app/m/missions?mission=999999"); await expect(m.getByTestId("mission-drawer")).toContainText("Mission introuvable", { timeout: 25_000 });
  const i = await app.as("Ines", "/app/i/missions/999999"); await expect(i.getByText("Mission introuvable")).toBeVisible({ timeout: 25_000 }); await i.goto("/app/i/missions/abc"); await expect(i.getByText("Identifiant invalide")).toBeVisible();
});
scenario({ id: "K-13", role: "Instrumentiste sans site", pre: "Ivan n'a aucune affiliation", expected: "Ivan se connecte, tous ses écrans s'ouvrent vides et sans erreur ; il ne peut prendre aucune mission.", tags: ["mobile"] }, "Compte sans site", async (app) => {
  const id = await mission(app, { mode: "POOL", day: 9 }); const p = await app.as("Ivan"); for (const u of I) { await p.goto(u); await ready(p); expect(path(p)).toBe(u); }
  await p.goto("/app/i/offers"); await expect(p.getByText("Aucune offre disponible")).toBeVisible(); expect(await forge(p, "POST", `/api/missions/${id}/claim`)).toBeGreaterThanOrEqual(403); app.allowed.push(/réponse 4\d\d POST .*claim/); expect(await status(app, id)).toBe("OPEN");
});
scenario({ id: "K-14", role: "Compte suspendu", expected: "La connexion est refusée et l'écran l'explique ; un compte réactivé peut de nouveau entrer." }, "Connexion d'un compte suspendu", async (app) => {
  await app.sql("UPDATE user SET active=0 WHERE id=?", [seed.users.Iris]); const p = await app.open("Iris"); await app.login(p, "Iris"); await expect(p.getByText(/suspendu/i)).toBeVisible(); await expect(p).toHaveURL(/login/);
  await app.sql("UPDATE user SET active=1 WHERE id=?", [seed.users.Iris]); await app.login(p, "Iris"); await expect(p).toHaveURL(/\/app\/i\/today/);
});
scenario({ id: "K-15", role: "Administrateur", expected: "La suspension depuis l'écran admin ferme aussitôt la session ouverte de la personne." }, "Suspendre un compte pendant sa session", async (app) => {
  const p = await app.as("Iris", "/app/i/offers"); await ready(p); const a = await app.as("Ada", "/app/admin/users"); await a.getByText("Iris Recette").first().click(); await a.getByRole("button", { name: /^Suspendre/ }).first().click();
  const confirm = a.getByRole("dialog").getByRole("button", { name: /Suspendre|Confirmer/ }).last(); if (await confirm.isVisible().catch(() => false)) await confirm.click();
  await expect.poll(() => app.one("SELECT active FROM user WHERE id=?", [seed.users.Iris])).toBe(0);
  await p.goto("/app/i/planning"); await expect(p).toHaveURL(/\/login/, { timeout: 20_000 });
});
scenario({ id: "K-16", role: "Chirurgien", pre: "Missions en brouillon, au pool, soumise et valorisée", expected: "Toutes les actions de manager envoyées avec le jeton du chirurgien sont refusées (403) et rien ne change en base.", timeout: 180_000 }, "Chirurgien : contourner l'interface", async (app) => {
  await tariffs(app); const draft = await mission(app, { day: 20 }), pool = await mission(app, { mode: "POOL", day: 21 }), sub = await mission(app, { inst: "Ines", day: -2 }); await encode(app, sub); await submit(app, sub); const bill = await billable(app);
  const calc = await app.one("SELECT id FROM financial_calculation WHERE mission_id=?", [bill]); const p = await app.as("Anne"); app.allowed.push(/réponse 403/);
  const before = await app.sql("SELECT id,status,instrumentist_id FROM mission ORDER BY id");
  for (const [m, u, b] of [["POST", "/api/missions", { siteId: 1, type: "BLOCK", schedulePrecision: "EXACT", startAt: `${day(30)}T08:00:00+01:00`, endAt: `${day(30)}T12:00:00+01:00`, surgeonUserId: seed.users.Anne }], ["POST", `/api/missions/${draft}/publish`, { scope: "POOL" }], ["POST", `/api/missions/${pool}/assign-directly`, { instrumentistId: seed.users.Ines }], ["POST", `/api/missions/${pool}/cancel`, { reason: "PROGRAM_CANCELLED" }], ["POST", `/api/missions/${pool}/claim`], ["POST", `/api/missions/${sub}/encoding/validate`, {}], ["POST", `/api/missions/${sub}/encoding/reject`, { comment: "x" }], ["PATCH", `/api/missions/${sub}/execution`, { actualEndAt: `${day(-2)}T18:00:00+01:00` }],
    ["GET", `/api/missions/${bill}/financial-calculations`], ["POST", `/api/financial-calculations/${calc}/lock`], ["GET", "/api/firm-invoices"], ["GET", "/api/instrumentist-statements"], ["GET", "/api/firm-billing/worklist"], ["GET", "/api/financial-statistics/overview?from=2026-01-01&to=2027-01-01"], ["GET", "/api/instrumentists"], ["GET", "/api/manager/instrumentist-hours?month=2026-12"], ["POST", "/api/firms", { name: "Pirate" }], ["POST", "/api/planning/v2/deploy", {}], ["GET", "/api/admin/users"], ["POST", `/api/admin/users/${seed.users.Anne}/change-role`, { role: "ADMIN" }]] as [string, string, unknown?][]) expect.soft(await forge(p, m, u, b), `${m} ${u}`).toBe(403);
  // Réaffectation par lot : la réponse est globale, le refus est donné mission par mission.
  const lot = await app.api("Anne", "POST", "/api/missions/reassignments", { items: [{ missionId: sub, mode: "DIRECT", instrumentistId: seed.users.Iris }] }); expect.soft(JSON.stringify(lot.body), "réaffectation par lot").toContain("FORBIDDEN");
  expect(await app.sql("SELECT id,status,instrumentist_id FROM mission ORDER BY id")).toEqual(before); expect(await app.one("SELECT COUNT(*) FROM firm")).toBe(1); expect(await app.one("SELECT status FROM financial_calculation WHERE id=?", [calc])).toBe("APPROVED");
});
scenario({ id: "K-17", role: "Instrumentiste", expected: "Valider son propre encodage, fixer son tarif, publier ou lire la facturation : tout est refusé (403).", timeout: 180_000 }, "Instrumentiste : contourner l'interface", async (app) => {
  const id = await mission(app, { inst: "Ines", day: -2 }); await encode(app, id); await submit(app, id); const other = await mission(app, { inst: "Iris", day: -3 }); const p = await app.as("Ines"); app.allowed.push(/réponse 403/);
  for (const [m, u, b] of [["POST", `/api/missions/${id}/encoding/validate`, {}], ["POST", `/api/instrumentists/${seed.users.Ines}/rates`, { rateType: "HOURLY_RATE", amount: "500" }], ["PATCH", `/api/instrumentists/${seed.users.Ines}/rates`, { hourlyRate: "500" }], ["POST", `/api/missions/${other}/interventions`, { interventionTypeId: 1, primaryFirmId: 1, orderIndex: 0 }], ["PATCH", `/api/missions/${other}/execution`, { actualStartAt: `${day(-3)}T08:00:00+01:00` }], ["POST", `/api/missions/${other}/submit`, {}], ["POST", "/api/missions", { siteId: 1, type: "BLOCK", schedulePrecision: "EXACT", startAt: `${day(30)}T08:00:00+01:00`, endAt: `${day(30)}T12:00:00+01:00`, surgeonUserId: seed.users.Anne }], ["GET", "/api/firm-invoices"], ["GET", "/api/instrumentist-statements"], ["GET", "/api/financial-statistics/overview?from=2026-01-01&to=2027-01-01"], ["GET", "/api/manager/instrumentist-hours?month=2026-12"], ["GET", "/api/admin/audit"], ["POST", `/api/instrumentists/${seed.users.Ines}/site-memberships`, { siteId: seed.sites.Beta }]] as [string, string, unknown?][]) expect.soft(await forge(p, m, u, b), `${m} ${u}`).toBe(403);
  expect(await status(app, id)).toBe("SUBMITTED"); expect(await app.one("SELECT COUNT(*) FROM instrumentist_rate")).toBe(0);
});
scenario({ id: "K-18", role: "Manager", expected: "Un manager ne peut pas utiliser les actions réservées à l'administrateur, même hors de l'écran." }, "Manager : contourner l'interface", async (app) => {
  const p = await app.as("Manon"); app.allowed.push(/réponse 403/); for (const [m, u, b] of [["GET", "/api/admin/users"], ["POST", `/api/admin/users/${seed.users.Manon}/change-role`, { role: "ADMIN" }], ["POST", `/api/admin/users/${seed.users.Ada}/suspend`], ["GET", "/api/admin/audit"], ["GET", "/api/admin/outbound-notifications"]] as [string, string, unknown?][]) expect.soft(await forge(p, m, u, b), `${m} ${u}`).toBe(403);
  expect(await app.one("SELECT roles FROM user WHERE id=?", [seed.users.Manon])).toEqual(expect.anything()); expect(await app.one("SELECT active FROM user WHERE id=?", [seed.users.Ada])).toBe(1);
});
scenario({ id: "K-19", role: "Chirurgien", pre: "La réponse « qui suis-je » est falsifiée dans le navigateur", expected: "Même en se faisant passer pour manager côté écran, aucune donnée n'est servie : le serveur refuse." }, "Falsifier son rôle dans le navigateur", async (app) => {
  await mission(app, { surgeon: "Bruno", inst: "Iris", day: 3 }); const p = await app.as("Anne"); app.allowed.push(/réponse 403/, /appel répété/);
  await p.route("**/api/me", async (r) => { const x = await r.fetch(); await r.fulfill({ response: x, json: { ...(await x.json()), role: "ADMIN" } }); });
  await p.goto("/app/m/billing/firm-invoices"); await p.waitForTimeout(4000); await expect(p.getByText("Firme Recette")).toHaveCount(0); await p.goto("/app/admin/users"); await p.waitForTimeout(4000); await expect(p.getByText("ines@surgicalhub.test")).toHaveCount(0);
  await p.goto("/app/m/missions"); await p.waitForTimeout(4000); await expect(p.getByText("Bruno Recette")).toHaveCount(0);
});
scenario({ id: "K-20", role: "Visiteur", expected: "Mauvais mot de passe et compte inconnu : même message en français ; bouton inactif sans saisie ; l'erreur disparaît à la correction.", tags: ["cross", "mobile"] }, "Erreurs de connexion", async (app) => {
  const p = await app.open(null); await p.goto("/login"); await expect(p.getByRole("button", { name: /se connecter/i })).toBeDisabled();
  await form(p, "manon@surgicalhub.test", "mauvais"); await expect(p.getByText("Email ou mot de passe incorrect.")).toBeVisible(); await p.locator('input[type="password"]:visible').fill("x"); await expect(p.getByText("Email ou mot de passe incorrect.")).toHaveCount(0);
  await form(p, "inconnu@surgicalhub.test", "mauvais"); await expect(p.getByText("Email ou mot de passe incorrect.")).toBeVisible(); await form(p, "  manon@surgicalhub.test ", PASSWORD); await expect(p).toHaveURL(/\/app\/m\//);
});
scenario({ id: "K-21", role: "Visiteur", expected: "Serveur injoignable : un message en français, jamais un texte technique anglais." }, "Connexion sans réseau", async (app) => {
  const p = await app.open(null); await p.goto("/login"); await p.route("**/api/auth/login", (r) => r.abort("internetdisconnected")); await form(p, "manon@surgicalhub.test", PASSWORD); await expect(p.getByText(/Erreur réseau|connexion internet|injoignable/i)).toBeVisible(); await expect(p.getByText("Network Error")).toHaveCount(0);
});
scenario({ id: "K-22", role: "Visiteur", pre: "Cinq mots de passe faux", expected: "Le sixième essai est refusé avec le temps d'attente, même avec le bon mot de passe ; 30 secondes plus tard, la connexion réussit. Un compte inconnu reçoit les mêmes messages." }, "Essais de mot de passe en série", async (app) => {
  const p = await app.open(null); app.allowed.push(/réponse 4(01|29)/, /appel répété/); await p.goto("/login"); const login = async (email: string, pw: string) => { const r = p.waitForResponse("**/api/auth/login"); await form(p, email, pw); return (await r).status(); };
  const codes = async (email: string) => { const c: number[] = []; for (let i = 0; i < 6; i++) c.push(await login(email, `faux${i}`)); await expect(p.getByText(/Trop de tentatives\. Réessayez dans \d+ secondes/)).toBeVisible(); return c; };
  expect(await codes("inconnu@surgicalhub.test")).toEqual([401, 401, 401, 401, 401, 429]); await p.goto("/login"); expect(await codes("manon@surgicalhub.test")).toEqual([401, 401, 401, 401, 401, 429]);
  expect(await login("manon@surgicalhub.test", PASSWORD)).toBe(429); await expect(p).toHaveURL(/\/login/); const rows = JSON.stringify(await app.sql("SELECT * FROM auth_throttle")); expect(rows).not.toContain("manon"); expect(rows).not.toContain("127.0.0.1");
  await p.waitForTimeout(31_000); expect(await login("manon@surgicalhub.test", PASSWORD)).toBe(200); await expect(p).toHaveURL(/\/app\/m/);
});
scenario({ id: "K-30", role: "Instrumentiste", pre: "Vingt adresses essaient le compte d'Ines", expected: "Un appareil inconnu doit attendre ; le téléphone d'Ines, déjà connu, se connecte sans attendre." }, "Attaque distribuée sur un compte", async (app) => {
  app.allowed.push(/réponse 4(01|29)/, /appel répété/); const phone = await app.as("Ines"); const tokens = await phone.evaluate(() => JSON.parse(localStorage.getItem("surgicalhub.devices.v1") ?? "[]").length); expect(tokens).toBe(1);
  const codes: number[] = []; for (let i = 1; i <= 21; i++) codes.push((await fetch(`${app.url}/api/auth/login`, { method: "POST", headers: { "Content-Type": "application/json", "X-Forwarded-For": `198.51.100.${i}` }, body: JSON.stringify({ email: "ines@surgicalhub.test", password: "faux" }) })).status); expect(codes).toEqual([...Array(20).fill(401), 429]);
  const other = await app.open(null); await app.login(other, "Ines"); await expect(other.getByText(/Trop de tentatives/)).toBeVisible();
  await phone.evaluate((k) => localStorage.removeItem(k), KEY); await app.login(phone, "Ines"); await expect(phone).toHaveURL(/\/app\/i/);
});
scenario({ id: "K-23", role: "Manager, instrumentiste", expected: "Retour à la connexion ; le bouton Précédent ne montre plus rien ; l'ancien jeton de session est révoqué sur le serveur.", tags: ["cross"] }, "Déconnexion", async (app) => {
  const p = await app.as("Manon", "/app/m/missions"); await ready(p); const old = await p.evaluate((k) => JSON.parse(localStorage.getItem(k)!).refreshToken, KEY); await p.locator("#account-menu-button").click(); await p.getByRole("menuitem", { name: "Se déconnecter" }).click(); await expect(p).toHaveURL(/\/login/);
  await p.goBack(); await expect(p).toHaveURL(/\/login|\/$/); await expect(p.getByText("Nouvelle mission")).toHaveCount(0); expect(await p.evaluate((k) => localStorage.getItem(k), KEY)).toBeNull();
  await expect.poll(async () => (await p.request.post("/api/auth/refresh", { data: { refresh_token: old } })).status()).toBe(401);
  const i = await app.as("Ines"); await i.getByRole("button", { name: "Se déconnecter" }).click(); await expect(i).toHaveURL(/\/login/);
});
scenario({ id: "K-24", role: "Manager", expected: "Jeton d'accès périmé : renouvelé sans que l'utilisateur s'en aperçoive." }, "Session renouvelée silencieusement", async (app) => {
  const p = await app.as("Manon", "/app/m/missions"); await ready(p); await p.evaluate((k) => { const a = JSON.parse(localStorage.getItem(k)!); a.accessToken = a.accessToken.replace(/\.[^.]+$/, ".perime"); localStorage.setItem(k, JSON.stringify(a)); }, KEY);
  await p.locator("#manager-nav").getByRole("link", { name: "Journal d'activité" }).click(); await expect(p.getByText("Toutes les actions effectuées")).toBeVisible(); await ready(p); await expect(p).toHaveURL(/journal/); expect(await p.evaluate((k) => localStorage.getItem(k)!.includes(".perime"), KEY)).toBe(false);
});
scenario({ id: "K-25", role: "Instrumentiste", expected: "Session révoquée : retour à la connexion avec « Votre session a expiré », puis reconnexion sur la page quittée." }, "Session expirée", async (app) => {
  const p = await app.as("Ines", "/app/i/hours"); await ready(p); await app.sql("DELETE FROM refresh_tokens"); await p.evaluate((k) => { const a = JSON.parse(localStorage.getItem(k)!); a.accessToken = a.accessToken.replace(/\.[^.]+$/, ".perime"); localStorage.setItem(k, JSON.stringify(a)); }, KEY);
  await p.reload(); await expect(p.getByText("Votre session a expiré. Veuillez vous reconnecter.")).toBeVisible(); await form(p, "ines@surgicalhub.test", PASSWORD); await expect(p).toHaveURL(/\/app\/i\/hours/);
});
scenario({ id: "K-26", role: "Manager", expected: "La déconnexion dans un onglet ferme l'autre ; la reconnexion rouvre les deux." }, "Deux onglets du même navigateur", async (app) => {
  const a = await app.as("Manon", "/app/m/missions"), b = await app.tab(a.context(), "Manon"); await b.goto("/app/m/journal"); await expect(b.getByText("Toutes les actions effectuées")).toBeVisible();
  await a.locator("#account-menu-button").click(); await a.getByRole("menuitem", { name: "Se déconnecter" }).click(); await expect(b).toHaveURL(/\/login/); await form(b, "manon@surgicalhub.test", PASSWORD); await expect(b).toHaveURL(/\/app\/m\//); await expect(a).toHaveURL(/\/app\/m\//);
});
scenario({ id: "K-27", role: "Manager", expected: "Sans « Rester connecté », fermer le navigateur ferme la session ; avec la case cochée, elle reste." }, "Rester connecté sur cet appareil", async (app) => {
  const relaunch = async (p: Page) => { const s = await p.context().storageState(); s.cookies = s.cookies.filter((c) => c.expires > 0); const n = await app.open("Manon", { storageState: s }); await n.goto("/app/m/missions"); await ready(n); return n; };
  const p = await app.open("Manon"); await p.goto("/login"); const box = p.getByLabel("Rester connecté sur cet appareil"); if ((await box.getAttribute("aria-checked")) === "true") await box.click(); await expect(p.getByText("Appareil partagé")).toBeVisible(); await form(p, "manon@surgicalhub.test", PASSWORD); await expect(p).toHaveURL(/\/app\/m/);
  await expect(await relaunch(p)).toHaveURL(/\/login/);
  const q = await app.open("Manon"); await q.goto("/login"); const c = q.getByLabel("Rester connecté sur cet appareil"); if ((await c.getAttribute("aria-checked")) !== "true") await c.click(); await expect(q.getByText("30 jours")).toBeVisible(); await form(q, "manon@surgicalhub.test", PASSWORD); await expect(q).toHaveURL(/\/app\/m/); await expect(await relaunch(q)).toHaveURL(/\/app\/m\/missions/);
});
scenario({ id: "K-28", role: "Visiteur", expected: "« Mot de passe oublié ? » envoie un lien à la seule personne concernée ; il change le mot de passe une fois, déconnecte ses appareils et la prévient. Une adresse inconnue reçoit la même réponse, sans e-mail.", tags: ["mobile"] }, "Mot de passe oublié", async (app) => {
  const open = await app.as("Ines", "/app/i/today"); await ready(open); const p = await app.open(null); await p.goto("/login"); app.allowed.push(/réponse 40[13]|réponse 422|réponse 401/);
  const ask = async (email: string) => { await p.getByRole("link", { name: /Mot de passe oublié/ }).focus(); await p.keyboard.press("Enter"); await expect(p.getByRole("heading", { name: "Mot de passe oublié" })).toBeVisible(); await p.getByLabel(/^E-mail/).fill(email); await p.keyboard.press("Enter"); const a = p.getByRole("alert"); await expect(a).toContainText("Si un compte actif correspond à cette adresse"); const t = await a.innerText(); await p.getByRole("link", { name: "Retour à la connexion" }).click(); return t; };
  const unknown = await ask("personne@surgicalhub.test"), known = await ask("ines@surgicalhub.test"); expect(known).toBe(unknown); await app.worker();
  const mails = await app.mails(); expect(mails.map((m) => [m.to, m.subject])).toEqual([["ines", "SurgicalHub — Choisir un nouveau mot de passe"]]);
  const path = (await app.mail(mails[0].id)).html.match(/href="[^"]*(\/reset-password#[^"]+)"/)![1]; const save = async (a: string, b = a) => { await p.getByLabel(/^Nouveau mot de passe/).fill(a); await p.getByLabel(/^Confirmer/).fill(b); await p.getByRole("button", { name: "Enregistrer" }).click(); };
  await p.goto(path); await save("Nouveau115!ok", "Nouveau115!ko"); await expect(p.getByRole("alert")).toContainText("différents"); await save("Nouveau115!ok"); await expect(p.getByRole("alert")).toContainText("Mot de passe modifié"); await app.shot(p, "mot-de-passe-modifie");
  await p.getByRole("link", { name: "Se connecter" }).click(); await app.login(p, "Ines"); await expect(p).toHaveURL(/\/login/); await app.login(p, "Ines", "Nouveau115!ok"); await expect(p).toHaveURL(/\/app\/i/);
  await open.reload(); await expect(open).toHaveURL(/\/login/, { timeout: 20_000 }); await app.worker(); expect((await app.mails()).map((m) => m.subject)).toContain("SurgicalHub — Votre mot de passe a été modifié");
  const again = await app.open(null); await again.goto(path); await again.getByLabel(/^Nouveau mot de passe/).fill("Encore115!ok"); await again.getByLabel(/^Confirmer/).fill("Encore115!ok"); await again.getByRole("button", { name: "Enregistrer" }).click(); await expect(again.getByRole("alert")).toContainText("Ce lien n'est plus valable");
});
scenario({ id: "K-31", role: "Manager", pre: "Deux appareils connectés", expected: "Changer son mot de passe depuis son profil exige l'actuel, garde cet appareil connecté et déconnecte l'autre.", tags: ["mobile"] }, "Changer de mot de passe", async (app) => {
  const other = await app.as("Manon", "/app/m/dashboard"); await ready(other); const p = await app.open(null); await p.goto("/login"); await app.login(p, "Manon"); await expect(p).toHaveURL(/\/app\/m/); app.allowed.push(/réponse 422|réponse 401/);
  const hash = () => app.one("SELECT password FROM user WHERE id=?", [seed.users.Manon]), before = await hash();
  await p.goto("/app/m/profile"); await p.getByRole("button", { name: "Changer de mot de passe" }).click(); const d = p.getByRole("dialog"), fill = async (current: string) => { await d.getByLabel(/^Mot de passe actuel/).fill(current); await d.getByLabel(/^Nouveau/).fill("Nouveau115!ok"); await d.getByLabel(/^Confirmer/).fill("Nouveau115!ok"); await d.getByRole("button", { name: "Enregistrer" }).click(); };
  await fill("faux"); await expect(d.getByRole("alert")).toContainText("Le mot de passe actuel n'est pas correct."); expect(await hash()).toBe(before); await fill(PASSWORD); await expect(d).toHaveCount(0); expect(await hash()).not.toBe(before); await expect(p.getByText("Vos autres appareils ont été déconnectés.")).toBeVisible();
  await p.reload(); await ready(p); await expect(p).toHaveURL(/\/app\/m\/profile/); await other.reload(); await expect(other).toHaveURL(/\/login/, { timeout: 20_000 }); await app.login(other, "Manon", "Nouveau115!ok"); await expect(other).toHaveURL(/\/app\/m/);
});
scenario({ id: "K-29", role: "Manager", pre: "Le rôle de Marc passe à chirurgien pendant sa session", expected: "À la page suivante, Marc n'a plus aucun accès manager." }, "Rôle modifié pendant la session", async (app) => {
  const p = await app.as("Marc", "/app/m/missions"); await ready(p); await app.sql("UPDATE user SET roles='[\"ROLE_SURGEON\"]' WHERE id=?", [seed.users.Marc]); await p.goto("/app/m/missions"); await expect(p).toHaveURL(/\/app\/s$/); app.allowed.push(/réponse 403/); expect(await forge(p, "GET", "/api/firm-invoices")).toBe(403);
});
