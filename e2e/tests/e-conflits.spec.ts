import { combo, choose, expect, scenario, seed, step } from "../lib/recette";
import { type Editor, editor, line, missions } from "../lib/construction";
import type { App } from "../lib/recette";

const R = "Manager", MON = "2027-03-01", TUE = "2027-03-02", WED = "2027-03-03";
const on = async (app: App, d: string) => (await missions(app, `DATE(m.start_at)='${d}'`)).map(line);
async function add(e: Editor, date: string, site: RegExp, surgeon: RegExp, inst?: RegExp, start = "", end = "", type = "") {
  await e.button("Ajouter un poste").click(); await e.panel.locator('input[type="date"]').first().fill(date);
  if (type) await e.panel.getByRole("button", { name: type }).or(e.panel.getByRole("radio", { name: type })).first().click();
  await choose(e.panel, /^Site/, site); await choose(e.panel, /^Chirurgien/, surgeon); const t = e.panel.locator('input[type="time"]'); if (start) await t.nth(0).fill(start); if (end) await t.nth(1).fill(end); if (inst) await choose(e.panel, /^Instrumentiste/, inst); await e.button("Ajouter au planning").click(); await e.settled();
}
const blocked = async (e: Editor) => { await expect(e.page.getByText("Conflit", { exact: false }).first()).toBeVisible(); await expect(e.button(/^Générer/)).toBeVisible(); };

scenario({ id: "E-01", role: R, expected: "Conflit bloquant signalé sur la ligne ; la génération est refusée avec un motif ; aucun e-mail aux managers.", tags: ["cross"] }, "Chirurgien à deux endroits au même moment", async (app) => {
  app.allowed.push(/409 POST .*generate/, /422 POST .*generate/); const e = await editor(app); await add(e, TUE, /Alpha/, /Bruno/); await blocked(e); await app.shot(e.page, "conflit");
  if (await e.button(/^Générer/).isEnabled()) { await e.button(/^Générer/).click(); await e.page.waitForTimeout(1500); } expect(await on(app, TUE)).toHaveLength(0); await app.expectSilence();
});
scenario({ id: "E-02", role: R, expected: "Iris, déjà prise au même moment à Beta, n'est pas proposée comme disponible à Alpha." }, "Instrumentiste déjà affectée sur un autre site", async (app) => {
  const e = await editor(app); await e.button("Ajouter un poste").click(); await e.panel.locator('input[type="date"]').first().fill(TUE); await choose(e.panel, /^Site/, /Alpha/); await choose(e.panel, /^Chirurgien/, /Anne/); await e.button("Ajouter au planning").click(); await e.settled(); await e.select(e.added("Alpha"));
  await combo(e.panel, /^Instrumentiste/).click(); await expect(e.page.getByRole("option", { name: /Ines/ })).toBeVisible(); await app.shot(e.page, "liste"); await expect(e.page.getByRole("option", { name: /Iris/ }).and(e.page.locator(':not([aria-disabled="true"])'))).toHaveCount(0);
});
scenario({ id: "E-03", role: R, expected: "Un chevauchement partiel d'une demi-heure à deux sites est un conflit." }, "Chevauchement partiel", async (app) => {
  const e = await editor(app); await add(e, TUE, /Alpha/, /Bruno/, undefined, "12:30", "17:00"); await blocked(e); await expect(e.added("12:30")).toContainText(/Conflit/);
});
scenario({ id: "E-04", role: R, expected: "Deux missions qui se suivent (13:00) sur le même site ne sont pas en conflit." }, "Missions consécutives", async (app) => {
  const e = await editor(app); await add(e, MON, /Alpha/, /Anne/, /Ines/, "13:00", "18:00"); await expect(e.added("13:00")).not.toContainText(/Conflit/); await e.generate(); expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne Ines DRAFT`, `${MON} 13:00-18:00 Alpha Anne Ines DRAFT`]);
});
scenario({ id: "E-05", role: R, expected: "Double salle au bloc pour le même chirurgien : autorisée." }, "Double salle opératoire", async (app) => {
  const e = await editor(app); await add(e, MON, /Alpha/, /Anne/, /Iris/); await e.generate(); expect(await on(app, MON)).toHaveLength(2);
});
scenario({ id: "E-06", role: R, expected: "Deux consultations au même moment pour le même chirurgien : conflit." }, "Consultations identiques", async (app) => {
  const e = await editor(app); await add(e, WED, /Alpha/, /Anne/, undefined, "", "", "Consultation"); await add(e, WED, /Alpha/, /Anne/, undefined, "", "", "Consultation"); await app.shot(e.page, "consultations"); await blocked(e);
});
scenario({ id: "E-07", role: R, pre: "Anne et Iris sont incompatibles", expected: "Iris ne peut pas être affectée à Anne ; le motif est neutre et visible." }, "Incompatibilité chirurgien-instrumentiste", async (app) => {
  const r = await app.api("Manon", "POST", "/api/incompatibilities", { surgeonId: seed.users.Anne, instrumentistId: seed.users.Iris }); expect(r.status, JSON.stringify(r.body)).toBeLessThan(300);
  const e = await editor(app); await e.select(e.row(MON)); await combo(e.panel, /^Instrumentiste/).click(); await app.shot(e.page, "liste"); const o = e.page.getByRole("option", { name: /Iris/ });
  if (await o.count() && (await o.first().getAttribute("aria-disabled")) !== "true") { await o.first().click(); await e.settled(); await blocked(e); } else { await e.page.keyboard.press("Escape"); }
  await step("Changer le chirurgien d'une ligne d'Iris vers Anne", async () => { await e.select(e.row(TUE)); await e.set("Chirurgien", /Anne/); await expect(e.row(TUE)).toContainText(/Conflit|Bloqu/); });
});
scenario({ id: "E-08", role: R, expected: "Une instrumentiste non affiliée est masquée par défaut, puis visible avec l'option dédiée." }, "Instrumentiste non affiliée au site", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await combo(e.panel, /^Instrumentiste/).click(); await expect(e.page.getByRole("option", { name: /Ines/ })).toBeVisible(); await expect(e.page.getByRole("option", { name: /Ilan/ })).toHaveCount(0);
  await e.page.keyboard.press("Escape"); await e.page.getByTestId("show-non-affiliated-toggle").click(); await e.page.waitForTimeout(500); await combo(e.panel, /^Instrumentiste/).click(); await expect(e.page.getByRole("option", { name: /Ilan/ })).toBeVisible(); await app.shot(e.page, "non-affiliees");
});
scenario({ id: "E-09", role: R, expected: "Une fin avant le début est refusée et ne crée aucune mission." }, "Horaires invalides", async (app) => {
  app.allowed.push(/4\d\d POST/); const e = await editor(app); await e.select(e.row(MON)); await e.time(1, "07:00"); await app.shot(e.page, "invalide"); if (await e.button(/^Générer/).isEnabled()) { await e.button(/^Générer/).click(); await e.page.waitForTimeout(1500); } expect(await on(app, MON)).toEqual([]);
});
scenario({ id: "E-10", role: R, expected: "Le conflit disparaît dès sa correction, sans recharger, et la génération aboutit." }, "Apparition puis résolution d'un conflit", async (app) => {
  const e = await editor(app); await add(e, TUE, /Alpha/, /Bruno/); await expect(e.added("Alpha")).toContainText(/Conflit/); await e.select(e.added("Alpha")); await e.set("Chirurgien", /Anne/); await expect(e.added("Alpha")).not.toContainText(/Conflit/); await expect(e.row(TUE, "Beta")).not.toContainText(/Conflit/); await e.generate(); expect(await on(app, TUE)).toHaveLength(2);
});
scenario({ id: "E-11", role: R, expected: "Retrait d'un poste et réaffectation de son instrumentiste dans le même enregistrement." }, "Retrait et réaffectation simultanés", async (app) => {
  const e = await editor(app); await e.generate(); await add(e, MON, /Alpha/, /Bruno/); await e.remove(e.row(MON, "Ines")); await e.select(e.added("Alpha")); await e.set("Instrumentiste", /Ines/); await e.save(); expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Bruno Ines DRAFT`]);
});
scenario({ id: "E-12", role: R, pre: "Mars déjà publié à Alpha ; Iris y est affectée un mardi", expected: "Une mission publiée ailleurs est prise en compte comme conflit pendant la construction d'Avril/Beta." }, "Conflit avec une mission déjà publiée", async (app) => {
  await app.sql("INSERT INTO mission (surgeon_id, site_id, instrumentist_id, created_by_id, start_at, end_at, type, status, schedule_precision, created_at, updated_at) SELECT ?,?,?,?, '2027-03-02 08:00:00','2027-03-02 13:00:00','BLOCK','ASSIGNED','EXACT',NOW(),NOW()", [seed.users.Anne, seed.sites.Alpha, seed.users.Iris, seed.users.Manon]);
  const e = await editor(app); await expect(e.row(TUE, "Beta")).toContainText(/Conflit|occup/i);
});
