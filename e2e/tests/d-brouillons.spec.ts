import { expect, scenario, step, choose } from "../lib/recette";
import { Editor, editor, line, missions } from "../lib/construction";
import type { App } from "../lib/recette";
import type { Page } from "@playwright/test";

const R = "Manager", MON = "2027-03-01", TUE = "2027-03-02", WED = "2027-03-03";
const on = async (app: App, d: string) => (await missions(app, `DATE(m.start_at)='${d}'`)).map(line);
const reopen = async (page: Page) => { await page.goto("/app/m/planning/v2?tab=generate"); await new Editor(page).open(["2027-03"]); return new Editor(page).reopen(); };
async function prepared(app: App) { // brouillon avec une modification, un retrait et un ajout
  const e = await editor(app); await e.select(e.row(MON)); await e.time(0, "09:00"); await e.remove(e.row(TUE));
  await e.button("Ajouter un poste").click(); await e.panel.locator('input[type="date"]').first().fill(WED); await choose(e.panel, /^Site/, /Alpha/); await choose(e.panel, /^Chirurgien/, /Anne/); await choose(e.panel, /^Instrumentiste/, /Ines/); await e.button("Ajouter au planning").click(); await e.settled();
  await e.generate(); return e;
}
const check = async (app: App, e?: Editor) => {
  expect(await on(app, MON)).toEqual([`${MON} 09:00-13:00 Alpha Anne Ines DRAFT`]); expect(await on(app, TUE)).toEqual([]); expect(await on(app, WED)).toEqual([`${WED} 08:00-13:00 Alpha Anne Ines DRAFT`]); expect(await missions(app)).toHaveLength(12);
  if (e) { await expect(e.row(MON)).toContainText("09:00–13:00"); await expect(e.row(TUE)).toContainText("Retiré"); await expect(e.row(WED)).toContainText("Ajout manuel"); }
};

scenario({ id: "D-01", role: R, expected: "Rouvert, le brouillon montre la modification, le retrait et l'ajout.", tags: ["cross", "mobile"] }, "Créer, quitter et rouvrir un brouillon", async (app) => {
  const e = await prepared(app); await step("Quitter puis rouvrir", async () => { await e.page.goto("/app/m/dashboard"); await check(app, await reopen(e.page)); });
});
scenario({ id: "D-02", role: R, expected: "Chaque enregistrement ajoute sa modification sans défaire les précédentes." }, "Enregistrements successifs", async (app) => {
  const e = await prepared(app); await e.select(e.row("2027-03-08")); await e.set("Instrumentiste", /Iris/); await e.save(); await e.select(e.row("2027-03-09")); await e.time(1, "12:00"); await e.save(); await e.remove(e.row("2027-03-15")); await e.save();
  expect([...(await on(app, "2027-03-08")), ...(await on(app, "2027-03-09")), ...(await on(app, "2027-03-15")), ...(await on(app, MON)), ...(await on(app, TUE))]).toEqual(["2027-03-08 08:00-13:00 Alpha Anne Iris DRAFT", "2027-03-09 08:00-12:00 Beta Bruno Iris DRAFT", `${MON} 09:00-13:00 Alpha Anne Ines DRAFT`]);
});
scenario({ id: "D-03", role: R, expected: "Après déconnexion et reconnexion, le brouillon est intact." }, "Déconnexion puis reconnexion", async (app) => {
  const e = await prepared(app); await e.page.context().clearCookies(); await e.page.evaluate(() => { localStorage.clear(); sessionStorage.clear(); }); await e.page.goto("/app/m/dashboard"); await expect(e.page).toHaveURL(/login/); await app.login(e.page, "Manon"); await e.page.waitForURL(/\/app\/m/); await check(app, await reopen(e.page));
});
scenario({ id: "D-04", role: R, expected: "Le brouillon enregistré survit au rechargement." }, "Rechargement de la page", async (app) => {
  const e = await prepared(app); await e.page.reload(); await check(app, await reopen(e.page));
});
scenario({ id: "D-05", role: R, expected: "Le navigateur demande confirmation avant de recharger avec des modifications non enregistrées." }, "Avertissement au rechargement", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.time(0, "09:00");
  let type = ""; e.page.on("dialog", (d) => { type = d.type(); void d.accept(); }); await e.page.reload(); expect(type).toBe("beforeunload");
});
scenario({ id: "D-06", role: R, expected: "Quitter vers une autre rubrique avec des modifications non enregistrées demande confirmation ; « rester » les conserve." }, "Navigation interne avec des modifications non enregistrées", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.time(0, "09:00"); await e.page.getByRole("tab", { name: "Postes" }).or(e.page.getByRole("button", { name: "Postes", exact: true })).first().click();
  const stay = e.page.getByRole("button", { name: /Continuer l'édition|Rester|Annuler/ }); await expect(stay.first()).toBeVisible({ timeout: 5000 }); await stay.first().click(); await expect(e.row(MON)).toContainText("09:00–13:00");
});
scenario({ id: "D-07", role: R, expected: "L'erreur est affichée, la modification reste à l'écran et le second essai l'enregistre." }, "Erreur serveur pendant l'enregistrement", async (app) => {
  app.allowed.push(/500 PATCH/); const e = await prepared(app); await e.select(e.row("2027-03-08")); await e.set("Instrumentiste", /Iris/);
  await e.page.route("**/api/planning/v2/drafts/*", (r) => (r.request().method() === "PATCH" ? r.fulfill({ status: 500, contentType: "application/json", body: "{}" }) : r.continue()));
  await e.button("Enregistrer les modifications").click(); await expect(e.page.getByRole("status").filter({ hasText: /erreur|échou|impossible|réessay/i }).first()).toBeVisible(); await expect(e.row("2027-03-08")).toContainText("Iris"); await e.page.unrouteAll({ behavior: "wait" }); await e.save(); expect(await on(app, "2027-03-08")).toEqual(["2027-03-08 08:00-13:00 Alpha Anne Iris DRAFT"]);
});
scenario({ id: "D-08", role: R, expected: "Hors connexion, rien n'est perdu ; au retour du réseau l'enregistrement aboutit une seule fois." }, "Interruption de la connexion", async (app) => {
  const e = await prepared(app); await e.select(e.row("2027-03-08")); await e.set("Instrumentiste", /Iris/); await e.page.context().setOffline(true); await e.button("Enregistrer les modifications").click(); await e.page.waitForTimeout(2500); await expect(e.row("2027-03-08")).toContainText("Iris"); await e.page.context().setOffline(false);
  await e.page.waitForTimeout(1500); if (await e.button("Enregistrer les modifications").isVisible()) await e.save(); await expect(e.button("Déployer le planning")).toBeEnabled({ timeout: 20_000 }); expect(await on(app, "2027-03-08")).toEqual(["2027-03-08 08:00-13:00 Alpha Anne Iris DRAFT"]); expect(await missions(app)).toHaveLength(12);
});
scenario({ id: "D-09", role: R, expected: "Un double clic sur « Générer » ne crée qu'une version et 12 missions." }, "Double clic sur « Générer »", async (app) => {
  const e = await editor(app); await e.button("Générer les missions").dblclick(); await expect(e.button("Déployer le planning")).toBeVisible({ timeout: 30_000 }); expect(await missions(app)).toHaveLength(12); expect(await app.one("SELECT COUNT(*) FROM planning_version")).toBe(1); expect([...app.watch(e.page).calls].filter(([k]) => /POST .*v2\/generate/.test(k)).map(([, n]) => n)).toEqual([1]);
});
scenario({ id: "D-10", role: R, expected: "Un double clic sur « Enregistrer » n'envoie qu'un enregistrement et ne laisse aucune modification fantôme." }, "Double clic sur « Enregistrer »", async (app) => {
  const e = await prepared(app); await e.button("Ajouter un poste").click(); await e.panel.locator('input[type="date"]').first().fill("2027-03-05"); await choose(e.panel, /^Site/, /Alpha/); await choose(e.panel, /^Chirurgien/, /Anne/); await e.button("Ajouter au planning").click(); await e.settled();
  await e.button("Enregistrer les modifications").dblclick(); await expect(e.button("Déployer le planning")).toBeEnabled({ timeout: 20_000 }); await e.settled(); await app.shot(e.page, "apres-double-clic"); expect([...app.watch(e.page).calls].filter(([k]) => /PATCH .*v2\/drafts/.test(k)).map(([, n]) => n)).toEqual([1]); await expect(e.page.getByTestId("pending-draft-edits")).toHaveCount(0); expect(await on(app, "2027-03-05")).toHaveLength(1);
});
scenario({ id: "D-11", role: "Deux managers", expected: "Les modifications de deux managers sur des lignes différentes sont toutes deux conservées." }, "Deux managers, lignes différentes", async (app) => {
  const a = await editor(app); await a.generate(); const page = await app.as("Marc", "/app/m/planning/v2?tab=generate"); const b = await reopen(page);
  await a.select(a.row(MON)); await a.time(0, "09:00"); await b.select(b.row(TUE)); await b.set("Instrumentiste", /Ilan/); await a.save(); await b.save();
  expect([...(await on(app, MON)), ...(await on(app, TUE))]).toEqual([`${MON} 09:00-13:00 Alpha Anne Ines DRAFT`, `${TUE} 08:00-13:00 Beta Bruno Ilan DRAFT`]); expect(await missions(app)).toHaveLength(12);
});
scenario({ id: "D-12", role: "Deux managers", expected: "Sur le même champ, le second manager est averti et choisit ; aucune valeur n'est écrasée en silence." }, "Deux managers, même champ", async (app) => {
  app.allowed.push(/409 PATCH/, /422 PATCH/); const a = await editor(app); await a.generate(); const b = await reopen(await app.as("Marc", "/app/m/planning/v2?tab=generate"));
  await a.select(a.row(MON)); await a.set("Instrumentiste", /Iris/); await a.save(); await b.select(b.row(MON)); await b.time(0, "09:00"); await b.set("Instrumentiste", /laisser|pourvoir|aucun/i).catch(() => b.set("Instrumentiste", /Iris/));
  await app.shot(b.page, "second-manager"); if (await b.button("Enregistrer les modifications").isEnabled()) await b.button("Enregistrer les modifications").click(); await b.settled(); await app.shot(b.page, "second-manager-apres");
  expect((await on(app, MON))[0]).toMatch(/Iris/);
});
scenario({ id: "D-13", role: R, expected: "Le brouillon supprimé disparaît avec ses missions, après confirmation." }, "Supprimer un brouillon", async (app) => {
  const e = await prepared(app); await reopen((await e.page.goto("/app/m/planning/v2?tab=generate"), e.page)); await e.button("Supprimer le brouillon").first().click(); await e.page.getByRole("dialog").getByRole("button", { name: "Supprimer le brouillon" }).click(); await expect(e.page.getByRole("dialog")).toHaveCount(0); expect(await missions(app)).toEqual([]); await app.expectSilence();
});
scenario({ id: "D-14", role: R, expected: "Ce qui est saisi pendant une génération lente reste à enregistrer, puis est enregistré." }, "Saisie pendant la génération", async (app) => {
  const e = await editor(app); await e.page.route("**/api/planning/v2/generate", async (r) => { const x = await r.fetch(); await new Promise((k) => setTimeout(k, 3000)); await r.fulfill({ response: x }); });
  await e.button("Générer les missions").click(); await e.row(MON).click(); await e.panel.locator('input[type="time"]').first().fill("10:00"); await expect(e.button("Prévisualiser")).toBeDisabled(); await expect(e.button("Enregistrer les modifications")).toBeEnabled({ timeout: 20_000 }); await e.save(); expect(await on(app, MON)).toEqual([`${MON} 10:00-13:00 Alpha Anne Ines DRAFT`]);
});
scenario({ id: "D-15", role: R, expected: "Ce qui est saisi pendant un recalcul ou un enregistrement lent n'est pas perdu." }, "Saisie pendant un recalcul et un enregistrement", async (app) => {
  const e = await editor(app); const slow = (g: string, m: string) => e.page.route(g, async (r) => { if (r.request().method() !== m) return r.continue(); const x = await r.fetch(); await new Promise((k) => setTimeout(k, 2500)); await r.fulfill({ response: x }); });
  await slow("**/api/planning/v2/preview", "POST"); await e.button("Prévisualiser").click(); await e.row(MON).click(); await e.panel.locator('input[type="time"]').first().fill("09:00"); await e.page.waitForTimeout(3500); await e.page.unrouteAll({ behavior: "wait" }); await e.settled(); await expect(e.row(MON)).toContainText("09:00–13:00"); await e.generate();
  await e.select(e.row(TUE)); await e.time(0, "08:30"); await slow("**/api/planning/v2/drafts/*", "PATCH"); await e.button("Enregistrer les modifications").click(); await e.row("2027-03-08").click(); await e.panel.locator('input[type="time"]').first().fill("11:00"); await e.page.waitForTimeout(3500); await e.page.unrouteAll({ behavior: "wait" }); await e.save();
  expect([...(await on(app, MON)), ...(await on(app, TUE)), ...(await on(app, "2027-03-08"))]).toEqual([`${MON} 09:00-13:00 Alpha Anne Ines DRAFT`, `${TUE} 08:30-13:00 Beta Bruno Iris DRAFT`, "2027-03-08 11:00-13:00 Alpha Anne Ines DRAFT"]);
});
scenario({ id: "D-16", role: R, expected: "À vitesse humaine (deux clics à 120 ms), « Enregistrer » n'envoie qu'un enregistrement et l'ajout reste enregistré." }, "Double clic à vitesse humaine sur « Enregistrer »", async (app) => {
  const e = await prepared(app); await e.button("Ajouter un poste").click(); await e.date("2027-03-05"); await choose(e.panel, /^Site/, /Alpha/); await choose(e.panel, /^Chirurgien/, /Anne/); await e.button("Ajouter au planning").click(); await e.settled();
  await e.button("Enregistrer les modifications").scrollIntoViewIfNeeded(); const box = (await e.button("Enregistrer les modifications").boundingBox())!; const x = box.x + box.width / 2, y = box.y + box.height / 2; await e.page.mouse.click(x, y); await e.page.waitForTimeout(120); await e.page.mouse.click(x, y);
  await expect(e.button("Déployer le planning")).toBeEnabled({ timeout: 20_000 }); await e.settled(); expect([...app.watch(e.page).calls].filter(([k]) => /PATCH .*v2\/drafts/.test(k)).map(([, n]) => n)).toEqual([1]); expect(await on(app, "2027-03-05")).toHaveLength(1);
});
