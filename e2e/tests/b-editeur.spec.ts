import { combo, choose, expect, scenario, seed, step } from "../lib/recette";
import { editor, line, missions } from "../lib/construction";
import type { App } from "../lib/recette";

const R = "Manager", MON = "2027-03-01", TUE = "2027-03-02", THU = "2027-03-04";
const on = async (app: App, d: string) => (await missions(app, `DATE(m.start_at)='${d}'`)).map(line);
const postsIntact = async (app: App) => {
  expect(await app.sql("SELECT p.id, p.surgeon_id, p.site_id, p.instrumentist_id, p.period, p.active FROM surgeon_schedule_post p ORDER BY id"))
    .toEqual(await app.sql("SELECT p.id, p.surgeon_id, p.site_id, p.instrumentist_id, p.period, p.active FROM surgicalhub_seed_e2e.surgeon_schedule_post p ORDER BY id"));
};

scenario({ id: "B-01", role: R, expected: "Seule l'occurrence du 1er mars change d'instrumentiste ; le poste récurrent reste intact.", tags: ["cross", "mobile"] }, "Changer l'instrumentiste d'une occurrence", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.set("Instrumentiste", /Iris/); await expect(e.row(MON)).toContainText("Modifié");
  await e.generate(); expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne Iris DRAFT`]); expect(await on(app, "2027-03-08")).toEqual(["2027-03-08 08:00-13:00 Alpha Anne Ines DRAFT"]); await postsIntact(app);
});
scenario({ id: "B-02", role: R, expected: "La mission est créée au nom de Bruno, ce jour-là seulement." }, "Changer le chirurgien", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.set("Chirurgien", /Bruno/); await e.generate();
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Bruno Ines DRAFT`]); await postsIntact(app);
});
scenario({ id: "B-03", role: R, expected: "Le site change ; l'instrumentiste affiliée aux deux sites est conservée." }, "Changer le site", async (app) => {
  const e = await editor(app); await e.select(e.row(TUE)); await e.set("Site", /Alpha/); await e.generate();
  expect(await on(app, TUE)).toEqual([`${TUE} 08:00-13:00 Alpha Bruno Iris DRAFT`]); await postsIntact(app);
});
scenario({ id: "B-04", role: R, expected: "Les horaires saisis sont ceux de la mission." }, "Changer les horaires", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.time(0, "07:30"); await e.time(1, "12:15"); await e.generate();
  expect(await on(app, MON)).toEqual([`${MON} 07:30-12:15 Alpha Anne Ines DRAFT`]);
});
scenario({ id: "B-05", role: R, expected: "« Après-midi » applique les horaires du site ; la mission est créée de 13:00 à 18:00." }, "Changer la période", async (app) => {
  const e = await editor(app); await e.select(e.row(MON));
  await e.panel.getByRole("button", { name: /Après-midi/ }).or(e.panel.getByRole("radio", { name: /Après-midi/ })).first().click(); await e.settled(); await e.generate();
  expect(await on(app, MON)).toEqual([`${MON} 13:00-18:00 Alpha Anne Ines DRAFT`]);
});
scenario({ id: "B-06", tags: ["cross", "mobile"], role: R, expected: "Tous les champs changés ensemble sont enregistrés ensemble." }, "Changer tous les champs d'une occurrence", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.set("Chirurgien", /Bruno/); await e.set("Site", /Beta/); await e.set("Instrumentiste", /Ilan/); await e.time(0, "09:00"); await e.time(1, "12:00"); await e.generate();
  expect(await on(app, MON)).toEqual([`${MON} 09:00-12:00 Beta Bruno Ilan DRAFT`]); await postsIntact(app);
});
scenario({ id: "B-07", role: R, expected: "Avertissement non bloquant ; la mission est créée ; aucune affiliation n'est ajoutée." }, "Chirurgien non affilié au site", async (app) => {
  const e = await editor(app); const n = await app.one("SELECT COUNT(*) FROM site_membership"); await e.select(e.row(MON)); await e.set("Chirurgien", /Carla/);
  await expect(e.panel.getByText(/affili/i).first()).toBeVisible(); await e.generate();
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Carla Ines DRAFT`]); expect(await app.one("SELECT COUNT(*) FROM site_membership")).toBe(n);
});
scenario({ id: "B-08", role: R, expected: "Le site Gamma, hors du groupe, n'est pas proposé ; le serveur le refuse aussi." }, "Site hors périmètre", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await combo(e.panel, /^Site/).click();
  await expect(e.page.getByRole("option", { name: /Alpha/ })).toBeVisible(); await expect(e.page.getByRole("option", { name: /Gamma/ })).toHaveCount(0);
  const key = (await e.row(MON).getAttribute("data-testid"))!.slice(5);
  const r = await app.api("Manon", "POST", "/api/planning/v2/generate", { siteGroupId: seed.group, year: 2027, month: 3, adjustments: [{ lineKey: key, action: "MODIFY", base: { siteId: seed.sites.Alpha }, changes: { siteId: seed.sites.Gamma } }] });
  expect(r.status).toBeGreaterThanOrEqual(400); expect(await app.one("SELECT COUNT(*) FROM mission")).toBe(0);
});
scenario({ id: "B-09", role: R, expected: "La mission est créée sans instrumentiste ; le poste garde sa titulaire." }, "Laisser à pourvoir", async (app) => {
  const e = await editor(app); await e.row(MON).getByRole("checkbox").check(); await e.page.getByTestId("bulk-leave-open").click(); await e.settled(); await e.generate();
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne à pourvoir DRAFT`]); await postsIntact(app);
});
scenario({ id: "B-10", role: R, expected: "Seul l'état final compte." }, "Modifications successives d'une même occurrence", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.set("Instrumentiste", /Iris/); await e.time(0, "08:30"); await e.set("Instrumentiste", /Ines/); await e.time(0, "10:00"); await e.set("Chirurgien", /Bruno/); await e.set("Chirurgien", /Anne/); await e.generate();
  expect(await on(app, MON)).toEqual([`${MON} 10:00-13:00 Alpha Anne Ines DRAFT`]);
});
scenario({ id: "B-11", role: R, expected: "Quatre occurrences modifiées, quatre missions conformes, les autres inchangées." }, "Modifier plusieurs occurrences", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.time(0, "09:00"); await e.select(e.row(TUE)); await e.set("Instrumentiste", /Ilan/); await e.select(e.row(THU)); await e.set("Instrumentiste", /Ines/); await e.select(e.row("2027-03-08")); await e.set("Chirurgien", /Bruno/);
  await expect(e.page.getByText(/4 modifications locales/)).toBeVisible(); await e.generate();
  expect([...(await on(app, MON)), ...(await on(app, TUE)), ...(await on(app, THU)), ...(await on(app, "2027-03-08"))]).toEqual([`${MON} 09:00-13:00 Alpha Anne Ines DRAFT`, `${TUE} 08:00-13:00 Beta Bruno Ilan DRAFT`, `${THU} 13:00-18:00 Alpha Bruno Ines DRAFT`, "2027-03-08 08:00-13:00 Alpha Bruno Ines DRAFT"]);
  expect(await missions(app)).toHaveLength(12);
});
scenario({ id: "B-12", role: R, expected: "Les valeurs d'origine reviennent et la ligne n'est plus marquée modifiée." }, "Rétablir les valeurs initiales", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.set("Instrumentiste", /Iris/); await e.time(0, "09:00");
  await e.panel.getByRole("button", { name: /Rétablir|Restaurer|valeurs initiales|valeurs d'origine/i }).first().click(); await e.settled();
  await expect(e.row(MON)).toContainText("08:00–13:00"); await expect(e.row(MON)).toContainText("Ines"); await expect(e.row(MON)).not.toContainText("Modifié");
});
scenario({ id: "B-13", role: R, expected: "« Tout réinitialiser » annule toutes les modifications non enregistrées." }, "Annuler toutes les modifications", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.time(0, "09:00"); await e.remove(e.row(TUE)); await e.button("Tout réinitialiser").click(); await e.settled();
  await expect(e.page.getByText(/modifications? locales?/)).toHaveCount(0); await e.generate(); expect(await missions(app)).toHaveLength(12);
});
scenario({ id: "B-14", role: R, expected: "L'occurrence retirée n'est pas créée ; elle reste visible comme « Retiré » ; le poste reste intact." }, "Retirer une occurrence", async (app) => {
  const e = await editor(app); await e.remove(e.row(MON)); await expect(e.row(MON)).toContainText("Retiré"); await e.generate(); expect(await on(app, MON)).toEqual([]); await expect(e.row(MON)).toContainText("Retiré"); await postsIntact(app);
});
scenario({ id: "B-15", role: R, expected: "Remise avant comme après génération, l'occurrence redevient une mission unique." }, "Remettre une occurrence retirée", async (app) => {
  const e = await editor(app); await e.remove(e.row(MON)); await e.button("Remettre dans le planning").click(); await e.settled(); await expect(e.row(MON)).toContainText("Ines");
  await e.remove(e.row(MON)); await e.generate(); await e.select(e.row(MON)); await e.button("Remettre dans le planning").click(); await e.settled(); await e.save();
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne Ines DRAFT`]);
});
scenario({ id: "B-16", role: R, expected: "La date d'une occurrence récurrente n'est pas modifiable sur place (D-198) ; retirée puis ajoutée au 3 mars, il n'en reste rien au 1er." }, "Déplacer une occurrence à une autre date", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await expect(e.panel.locator('input[type="date"]')).toHaveCount(0); await e.remove(e.row(MON)); await e.button("Ajouter un poste").click(); await e.date("2027-03-03"); await choose(e.panel, /^Site/, /Alpha/); await choose(e.panel, /^Chirurgien/, /Anne/); await choose(e.panel, /^Instrumentiste/, /Ines/); await e.button("Ajouter au planning").click(); await e.settled(); await e.generate(); expect(await on(app, MON)).toEqual([]); expect(await on(app, "2027-03-03")).toEqual(["2027-03-03 08:00-13:00 Alpha Anne Ines DRAFT"]); expect(await missions(app)).toHaveLength(12);
});
scenario({ id: "B-17", role: R, expected: "L'affectation groupée s'applique à toutes les lignes cochées." }, "Affecter plusieurs lignes à la fois", async (app) => {
  const e = await editor(app); for (const d of [MON, "2027-03-08", THU]) await e.row(d).getByRole("checkbox").check();
  await choose(e.page, /Assigner à/, /Iris/); await e.button("Assigner").click(); await e.settled(); await e.generate();
  expect((await missions(app, "i.firstname='Iris' AND h.name='Alpha'")).map((m) => m.d)).toEqual([MON, THU, "2027-03-08"]);
});
scenario({ id: "B-18", role: R, expected: "« Ignorer la sélection » retire toutes les lignes cochées." }, "Retirer plusieurs lignes à la fois", async (app) => {
  const e = await editor(app); for (const d of [MON, TUE, THU]) await e.row(d).getByRole("checkbox").check();
  await e.button("Ignorer la sélection").click(); await e.settled(); await e.generate(); expect(await missions(app)).toHaveLength(9);
});
scenario({ id: "B-19", role: R, expected: "Pendant « Déployer », l'éditeur est en lecture seule ; une fois publié, la mission est unique." }, "Verrouillage pendant le déploiement du planning", async (app) => {
  const e = await editor(app); await e.generate(); await e.select(e.row(MON));
  let go!: () => void; const gate = new Promise<void>((r) => (go = r));
  await e.page.route("**/api/planning/v2/deploy", async (r) => { await gate; await r.continue(); });
  await step("Déployer, puis essayer de modifier", async () => {
    await e.button("Déployer le planning").click(); await expect(e.page.getByTestId("deploying")).toBeVisible();
    await expect(e.panel.locator('input[type="time"]').first()).toBeDisabled(); await expect(e.button("Prévisualiser")).toBeDisabled(); await expect(e.button("Ajouter un poste")).toHaveCount(0); await expect(e.row(MON).getByRole("checkbox")).toBeDisabled(); await app.shot(e.page, "verrou");
  });
  go(); await expect(e.page.getByText(/Planning déployé — 12 mission/).first()).toBeVisible({ timeout: 30_000 });
  expect(await app.sql("SELECT status, COUNT(*) n FROM mission GROUP BY 1 ORDER BY 1")).toEqual([{ status: "ASSIGNED", n: 10 }, { status: "OPEN", n: 2 }]);
});
