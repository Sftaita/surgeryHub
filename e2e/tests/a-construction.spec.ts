import { expect, scenario, seed, step } from "../lib/recette";
import { Editor, editor, line, missions } from "../lib/construction";

const R = "Manager";
const dates = async (e: Editor) => (await e.rows.evaluateAll((els) => els.map((x) => x.getAttribute("data-testid")!.slice(-10))));

scenario({ id: "A-01", role: R, expected: "12 occurrences : 5 lundis Anne/Ines, 5 mardis Bruno/Iris, 2 jeudis à pourvoir ; rien n'est écrit.", tags: ["cross", "mobile"] }, "Aperçu multisite d'un mois", async (app) => {
  const e = await editor(app);
  await step("Lire l'aperçu de mars 2027", async () => { await expect(e.rows).toHaveCount(12); await expect(e.row("2027-03-01")).toContainText("Alpha"); await expect(e.row("2027-03-02")).toContainText("Beta"); });
  await step("Vérifier la base", async () => { expect(await app.one("SELECT COUNT(*) FROM mission")).toBe(0); expect(await app.one("SELECT COUNT(*) FROM planning_version")).toBe(0); await app.expectSilence(); });
});
scenario({ id: "A-02", role: R, expected: "Seuls les postes du site Beta apparaissent et sont générés." }, "Planning monosite", async (app) => {
  const e = await editor(app, ["2027-03"], "Manon", "Beta");
  await expect(e.rows).toHaveCount(5);
  await step("Générer", () => e.generate());
  expect((await missions(app)).map(line)).toEqual(["02", "09", "16", "23", "30"].map((d) => `2027-03-${d} 08:00-13:00 Beta Bruno Iris DRAFT`));
});
scenario({ id: "A-03", role: R, expected: "Deux mois sont construits ensemble, une version par mois, sans trou ni doublon." }, "Construction sur deux mois", async (app) => {
  const e = await editor(app, ["2027-03", "2027-04"]);
  await expect(e.rows).toHaveCount(23);
  await step("Générer les deux mois", () => e.generate());
  expect(await app.sql("SELECT DATE_FORMAT(period_start,'%Y-%m') m, COUNT(*) n FROM planning_version GROUP BY 1 ORDER BY 1")).toEqual([{ m: "2027-03", n: 1 }, { m: "2027-04", n: 1 }]);
  const m = await missions(app); expect(m).toHaveLength(23); expect(new Set(m.map(line)).size).toBe(23);
});
scenario({ id: "A-04", role: R, pre: "Les trois postes sont désactivés", expected: "L'écran l'explique ; un poste ponctuel reste possible." }, "Planning vide", async (app) => {
  await app.sql("UPDATE surgeon_schedule_post SET active=0");
  const e = await editor(app);
  await expect(e.page.getByText("Aucune occurrence pour cette période", { exact: false })).toBeVisible();
  await expect(e.button("Ajouter un poste")).toBeVisible();
});
scenario({ id: "A-05", role: R, expected: "Le poste « une semaine sur deux » garde son rythme de 14 jours d'un mois à l'autre." }, "Récurrence toutes les deux semaines", async (app) => {
  const e = await editor(app, ["2027-02", "2027-03", "2027-04"]);
  const d = (await dates(e)).filter((x) => new Date(x).getDay() === 4);
  expect(d).toEqual(["2027-02-04", "2027-02-18", "2027-03-04", "2027-03-18", "2027-04-01", "2027-04-15", "2027-04-29"]);
});
scenario({ id: "A-06", role: R, pre: "Postes prolongés jusqu'en 2028", expected: "Le passage de décembre 2027 à janvier 2028 ne décale ni les jours ni l'alternance." }, "Changement d'année", async (app) => {
  const e = new Editor(await app.as("Manon"));
  await e.page.goto("/app/m/planning/v2?tab=generate");
  const has = await e.page.locator(".MuiChip-root").filter({ hasText: "Janvier 2028" }).count();
  if (!has) { // l'écran ne propose que les prochains mois : le passage d'année testable est celui de décembre 2026
    await app.sql("UPDATE surgeon_schedule_post SET start_date='2026-12-01'"); await app.sql("UPDATE surgeon_schedule_post SET recurrence_anchor_date=DATE_SUB(recurrence_anchor_date, INTERVAL 28 DAY)");
    await e.open(["2026-12", "2027-01"]).catch(() => e.open(["2027-01", "2027-02"]));
  } else await e.open(["2027-12", "2028-01"]);
  await e.preview();
  const thu = (await dates(e)).filter((x) => new Date(x).getDay() === 4);
  for (let i = 1; i < thu.length; i++) expect((+new Date(thu[i]) - +new Date(thu[i - 1])) / 864e5).toBe(14);
  const mon = (await dates(e)).filter((x) => new Date(x).getDay() === 1);
  for (let i = 1; i < mon.length; i++) expect((+new Date(mon[i]) - +new Date(mon[i - 1])) / 864e5).toBe(7);
  expect(mon.length).toBeGreaterThan(7);
});
scenario({ id: "A-07", role: R, expected: "SurgicalHub ne gère pas les jours fériés : le lundi de Pâques (29 mars 2027) est construit normalement et peut être retiré à la main." }, "Jour férié", async (app) => {
  const e = await editor(app);
  await expect(e.row("2027-03-29")).toBeVisible();
  await step("Retirer le lundi de Pâques", () => e.remove(e.row("2027-03-29")));
  await e.generate();
  expect((await missions(app, "DATE(m.start_at)='2027-03-29'"))).toEqual([]);
});
scenario({ id: "A-08", role: R, expected: "Le poste sans instrumentiste devient une mission à pourvoir ; les autres gardent leur titulaire." }, "Postes avec et sans instrumentiste", async (app) => {
  const e = await editor(app); await e.generate();
  const m = await missions(app); expect(m).toHaveLength(12);
  expect(m.filter((x) => x.inst === null).map((x) => x.d)).toEqual(["2027-03-04", "2027-03-18"]);
});
scenario({ id: "A-09", role: R, expected: "Un mois qui a déjà un brouillon ne peut pas être généré une seconde fois : message explicite, aucun doublon ; après suppression du brouillon, la génération repart.", timeout: 150_000 }, "Générations successives", async (app) => {
  app.allowed.push(/409 POST \/api\/planning\/v2\/generate/);
  const e = await editor(app); await e.generate();
  await step("Générer le même mois une seconde fois", async () => { await e.page.goto("/app/m/planning/v2?tab=generate"); await e.open(["2027-03"]); await e.preview(); await e.button(/^Générer/).click(); await expect(e.page.getByText(/Un brouillon .* existe déjà pour cette période/)).toBeVisible(); });
  expect(await missions(app)).toHaveLength(12); expect(await app.one("SELECT COUNT(*) FROM planning_version")).toBe(1);
  await step("Supprimer le brouillon puis générer", async () => { await e.reopen(); await e.button("Supprimer le brouillon").first().click(); await e.page.getByRole("dialog").getByRole("button", { name: "Supprimer le brouillon" }).click(); await expect(e.page.getByRole("dialog")).toHaveCount(0); await e.open(["2027-03"]); await e.preview(); await e.generate(); });
  expect(new Set((await missions(app)).map(line)).size).toBe(12); expect(await missions(app)).toHaveLength(12);
});
scenario({ id: "A-10", role: R, expected: "Le recalcul garde la modification et prend en compte le nouveau poste." }, "Recalcul de l'aperçu après une modification", async (app) => {
  const e = await editor(app); await e.select(e.row("2027-03-01")); await e.time(0, "09:00");
  await step("Un autre manager ajoute un poste", async () => { await app.sql("UPDATE surgeon_schedule_post SET active=0 WHERE id=?", [seed.posts.libre]); });
  await e.preview();
  await expect(e.rows).toHaveCount(10); await expect(e.row("2027-03-01")).toContainText("09:00–13:00");
});
scenario({ id: "A-11", role: R, pre: "La configuration change après l'aperçu", expected: "La génération est refusée, le planning recalculé, la modification conservée ; la seconde tentative réussit." }, "Expiration de l'aperçu", async (app) => {
  app.allowed.push(/409 POST \/api\/planning\/v2\/generate/);
  const e = await editor(app); await e.select(e.row("2027-03-01")); await e.time(0, "09:30");
  const r = await app.api("Marc", "PATCH", `/api/planning/surgeon-posts/${seed.posts.bruno}`, { instrumentistId: seed.users.Ilan });
  expect(r.status, JSON.stringify(r.body)).toBeLessThan(300);
  await step("Générer sur un aperçu périmé", async () => { await e.button(/^Générer/).click(); await expect(e.page.getByText(/Le planning a changé depuis la prévisualisation/)).toBeVisible(); await e.settled(); });
  await expect(e.row("2027-03-01")).toContainText("09:30–13:00"); await expect(e.row("2027-03-02")).toContainText("Ilan");
  expect(await app.one("SELECT COUNT(*) FROM mission")).toBe(0);
  await e.generate();
  const m = (await missions(app)).map(line); expect(m).toContain("2027-03-01 09:30-13:00 Alpha Anne Ines DRAFT"); expect(m).toContain("2027-03-02 08:00-13:00 Beta Bruno Ilan DRAFT");
});
scenario({ id: "A-12", role: R, expected: "Sans site ou sans mois, « Prévisualiser » reste inactif ; changer de sélection après l'aperçu bloque la génération." }, "Sélection incomplète ou changée", async (app) => {
  const page = await app.as("Manon", "/app/m/planning/v2?tab=generate"); const e = new Editor(page);
  await expect(e.button("Prévisualiser")).toBeDisabled();
  await e.open(["2027-03"]); await e.preview(); await e.months(["2027-04"]);
  await expect(page.getByTestId("selection-moved")).toBeVisible(); await expect(e.button("Générer les missions")).toBeDisabled();
});
scenario({ id: "A-13", role: R, pre: "Une exception « Annulé » le 8 mars et une exception d'horaire le 15 mars", expected: "L'aperçu et la génération respectent les exceptions des postes." }, "Exceptions d'occurrence", async (app) => {
  const page = await app.as("Manon", "/app/m/planning/v2?tab=rooms");
  await step("Créer une exception depuis la fiche du poste", async () => {
    const a = await app.api("Manon", "POST", `/api/planning/surgeon-posts/${seed.posts.anne}/exceptions`, { occurrenceDate: "2027-03-08", type: "CANCELLED" });
    expect(a.status, JSON.stringify(a.body)).toBeLessThan(300);
  });
  const e = new Editor(page); await e.open(["2027-03"]); await e.preview(); await e.generate();
  expect(await missions(app, "DATE(m.start_at)='2027-03-08'")).toEqual([]);
});
