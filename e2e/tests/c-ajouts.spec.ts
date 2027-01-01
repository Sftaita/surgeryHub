import { choose, expect, scenario, step } from "../lib/recette";
import { type Editor, editor, line, missions } from "../lib/construction";

const R = "Manager", WED = "2027-03-03";
type V = { date?: string; site: RegExp; surgeon: RegExp; inst?: RegExp; type?: "Consultation"; start?: string; end?: string };
async function add(e: Editor, v: V) {
  if (v.date) await e.panel.locator('input[type="date"]').first().fill(v.date);
  if (v.type) await e.panel.getByRole("button", { name: v.type }).or(e.panel.getByRole("radio", { name: v.type })).first().click();
  await choose(e.panel, /^Site/, v.site); await choose(e.panel, /^Chirurgien/, v.surgeon);
  const t = e.panel.locator('input[type="time"]');
  if (v.start) await t.nth(0).fill(v.start); if (v.end) await t.nth(1).fill(v.end);
  await expect(t.nth(1)).not.toHaveValue(""); if (v.inst) await choose(e.panel, /^Instrumentiste/, v.inst);
  await e.button("Ajouter au planning").click(); await e.settled();
}
const general = async (e: Editor, v: V) => { await e.button("Ajouter un poste").click(); await add(e, v); };

scenario({ id: "C-01", role: R, expected: "Le poste ponctuel est créé à la date choisie, sans poste récurrent supplémentaire.", tags: ["cross", "mobile"] }, "Ajout depuis le bouton général, avant la première génération", async (app) => {
  const e = await editor(app); await general(e, { date: WED, site: /Alpha/, surgeon: /Anne/, inst: /Ines/ }); await expect(e.added("Ines")).toContainText("Ajout manuel"); await e.generate();
  expect((await missions(app, `DATE(m.start_at)='${WED}'`)).map(line)).toEqual([`${WED} 08:00-13:00 Alpha Anne Ines DRAFT`]); expect(await app.one("SELECT COUNT(*) FROM surgeon_schedule_post")).toBe(3);
});
scenario({ id: "C-02", role: R, expected: "La date de la journée est déjà remplie." }, "Ajout depuis une journée", async (app) => {
  const e = await editor(app); await e.page.getByRole("button", { name: /Ajouter un poste le Mardi · 2 / }).click(); await expect(e.panel.locator('input[type="date"]').first()).toHaveValue("2027-03-02");
  await add(e, { site: /Alpha/, surgeon: /Anne/ }); await e.generate(); expect(await missions(app, "DATE(m.start_at)='2027-03-02'")).toHaveLength(2);
});
scenario({ id: "C-03", role: R, expected: "L'ajout au brouillon existant crée une seule mission de plus." }, "Ajout dans un brouillon existant", async (app) => {
  const e = await editor(app); await e.generate(); await general(e, { date: WED, site: /Beta/, surgeon: /Carla/, inst: /Ilan/ }); await e.save();
  expect(await missions(app)).toHaveLength(13); expect((await missions(app, `DATE(m.start_at)='${WED}'`)).map(line)).toEqual([`${WED} 08:00-13:00 Beta Carla Ilan DRAFT`]);
});
scenario({ id: "C-04", role: R, expected: "Sans instrumentiste, l'ajout est une mission à pourvoir." }, "Ajout sans instrumentiste", async (app) => {
  const e = await editor(app); await general(e, { date: WED, site: /Alpha/, surgeon: /Anne/ }); await e.generate(); expect((await missions(app, `DATE(m.start_at)='${WED}'`)).map(line)).toEqual([`${WED} 08:00-13:00 Alpha Anne à pourvoir DRAFT`]);
});
scenario({ id: "C-05", role: R, expected: "Deux salles du même chirurgien au même site et aux mêmes heures sont deux missions distinctes." }, "Deux ajouts identiques au bloc (double salle)", async (app) => {
  const e = await editor(app); for (const i of [/Ines/, /Iris/]) await general(e, { date: WED, site: /Alpha/, surgeon: /Anne/, inst: i }); await e.generate();
  expect((await missions(app, `DATE(m.start_at)='${WED}'`)).map(line).sort()).toEqual([`${WED} 08:00-13:00 Alpha Anne Ines DRAFT`, `${WED} 08:00-13:00 Alpha Anne Iris DRAFT`]);
});
scenario({ id: "C-06", role: R, expected: "La mission créée est une consultation." }, "Ajout d'une consultation", async (app) => {
  const e = await editor(app); await general(e, { date: WED, site: /Alpha/, surgeon: /Anne/, inst: /Ines/, type: "Consultation" }); await e.generate(); expect((await missions(app, `DATE(m.start_at)='${WED}'`)).map((m) => m.type)).toEqual(["CONSULTATION"]);
});
scenario({ id: "C-07", role: R, expected: "Modifié avant puis après génération, l'ajout reste une mission unique ; retiré, il disparaît." }, "Modifier puis retirer un ajout", async (app) => {
  const e = await editor(app); await general(e, { date: WED, site: /Alpha/, surgeon: /Anne/, inst: /Ines/ }); await e.select(e.added("Ines")); await e.time(0, "09:00"); await e.generate();
  const [{ id }] = await app.sql("SELECT id FROM mission WHERE DATE(start_at)=?", [WED]);
  await e.select(e.row(WED, "Ines")); await e.set("Instrumentiste", /Iris/); await e.save(); expect((await missions(app, `DATE(m.start_at)='${WED}'`)).map(line)).toEqual([`${WED} 09:00-13:00 Alpha Anne Iris DRAFT`]); expect(await app.one("SELECT id FROM mission WHERE DATE(start_at)=?", [WED])).toBe(id);
  await e.select(e.row(WED, "Iris")); await e.button("Supprimer cet ajout").click(); await e.settled(); await e.save(); expect(await missions(app, `DATE(m.start_at)='${WED}'`)).toEqual([]);
});
scenario({ id: "C-08", role: R, expected: "Rouvert, modifié et enregistré plusieurs fois, le brouillon garde un seul exemplaire de l'ajout." }, "Aucun doublon d'ajout", async (app) => {
  const e = await editor(app); await general(e, { date: WED, site: /Alpha/, surgeon: /Anne/, inst: /Ines/ }); await e.generate();
  for (const t of ["08:15", "08:30"]) await step(`Rouvrir et enregistrer (${t})`, async () => { await e.page.goto("/app/m/planning/v2?tab=generate"); await e.open(["2027-03"]); await e.reopen(); await e.select(e.row(WED, "Ines")); await e.time(0, t); await e.save(); });
  expect(await missions(app, `DATE(m.start_at)='${WED}'`)).toHaveLength(1); expect(await missions(app)).toHaveLength(13);
});
scenario({ id: "C-09", role: R, expected: "« Ajouter au planning » reste inactif tant qu'un champ obligatoire manque." }, "Champs obligatoires d'un ajout", async (app) => {
  const e = await editor(app); await e.button("Ajouter un poste").click(); await expect(e.button("Ajouter au planning")).toBeDisabled(); await choose(e.panel, /^Site/, /Alpha/); await expect(e.button("Ajouter au planning")).toBeDisabled();
  await e.panel.getByRole("button", { name: "Annuler" }).click(); await expect(e.rows).toHaveCount(12);
});
scenario({ id: "C-10", role: R, expected: "Une date hors du mois construit n'est pas acceptée." }, "Ajout hors de la période", async (app) => {
  const e = await editor(app); await e.button("Ajouter un poste").click(); const d = e.panel.locator('input[type="date"]').first(); await d.fill("2027-05-03"); await choose(e.panel, /^Site/, /Alpha/); await choose(e.panel, /^Chirurgien/, /Anne/);
  if (await e.button("Ajouter au planning").isEnabled()) { await e.button("Ajouter au planning").click(); await e.settled(); }
  await expect(e.page.locator('[data-testid^="line-add:"]:not(:has-text("Conflit"))')).toHaveCount(0);
});
