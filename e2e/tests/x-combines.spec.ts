// X — Scénarios combinés demandés dans le cahier de recette.
import { expect, scenario, step, seed, choose } from "../lib/recette";
import { Editor, editor, line, missions } from "../lib/construction";
import { asGlobal, pdfLines, pdfText, received } from "../lib/publication";

const MON = "2027-03-01", TUE = "2027-03-02", WED = "2027-03-03";
const on = async (app: any, d: string) => (await missions(app, `DATE(m.start_at)='${d}'`)).map(line);
async function add(e: Editor, date: string, site: RegExp, surgeon: RegExp, inst?: RegExp) { await e.button("Ajouter un poste").click(); await e.date(date); await choose(e.panel, /^Site/, site); await choose(e.panel, /^Chirurgien/, surgeon); if (inst) await choose(e.panel, /^Instrumentiste/, inst); await e.button("Ajouter au planning").click(); await e.settled(); }

scenario({ id: "X-01", tags: ["cross"], role: "Manager, chirurgien", timeout: 150_000, expected: "Après l'absence du remplaçant, le conflit est signalé, corrigé, enregistré et publié ; base, écran et PDF concordent." }, "Chirurgien et site modifiés, absence, recalcul, enregistrement, réouverture, publication", async (app) => {
  app.allowed.push(/409 PATCH/); const e = await editor(app); await e.select(e.row(MON)); await e.set("Site", /Beta/); await e.set("Chirurgien", /Bruno/); await e.set("Instrumentiste", /Ilan/); await e.generate(); expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Beta Bruno Ilan DRAFT`]);
  await step("Le chirurgien remplaçant déclare une absence", async () => { const p = await app.as("Bruno", "/app/s/absences"); await p.getByRole("button", { name: /Ajouter une absence/ }).first().click(); await p.locator('input[type="date"]:visible').first().fill(MON); await p.getByRole("button", { name: "Créer l'absence" }).click(); await expect(p.getByText(/Absence enregistrée/).first()).toBeVisible(); });
  await step("Recalculer", async () => { await e.page.goto("/app/m/planning/v2?tab=generate"); await e.open(["2027-03"]); await e.reopen(); await app.shot(e.page, "absence-signalee"); await expect(e.row(MON)).toContainText(/Conflit|absent|Retiré|Libéré/i); });
  await step("Corriger et enregistrer", async () => { await e.select(e.row(MON)); await e.set("Chirurgien", /Carla/); await e.save(); });
  await step("Rouvrir et publier", async () => { await e.page.goto("/app/m/planning/v2?tab=generate"); await e.open(["2027-03"]); await e.reopen(); await expect(e.row(MON)).toContainText("Beta"); await e.save(); await e.deploy(); await app.worker(); });
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Beta Carla Ilan ASSIGNED`]); const live = await missions(app, "m.status<>'CANCELLED'"); const m = await received(app, "manon", /Déploiement confirmé/); expect(pdfLines(pdfText(m.files[0].data))).toEqual(live.map(asGlobal).sort());
});
scenario({ id: "X-02", tags: ["cross", "mobile"], role: "Manager", timeout: 150_000, expected: "Malgré l'expiration de l'aperçu, l'ajout et le retrait sont conservés, en un seul exemplaire, jusqu'à la publication." }, "Ajout manuel, retrait récurrent, expiration de l'aperçu, nouvelle génération, publication", async (app) => {
  app.allowed.push(/409 POST .*generate/); const e = await editor(app); await add(e, WED, /Alpha/, /Anne/, /Ines/); await e.remove(e.row(TUE));
  await step("Un poste change pendant la construction", async () => { await app.sql("UPDATE surgeon_schedule_post SET instrumentist_id=? WHERE id=?", [seed.users.Iris, seed.posts.anne]); });
  await step("Première tentative : aperçu expiré", async () => { await e.button(/^Générer/).click(); await expect(e.page.getByText(/a changé depuis la prévisualisation/)).toBeVisible(); await e.settled(); expect(await missions(app)).toEqual([]); await expect(e.added("Ines")).toBeVisible(); await expect(e.row(TUE)).toContainText("Retiré"); });
  await e.page.waitForTimeout(2500); await e.generate(); await e.deploy(); expect(await on(app, WED)).toEqual([`${WED} 08:00-13:00 Alpha Anne Ines ASSIGNED`]); expect(await on(app, TUE)).toEqual([]); expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne Iris ASSIGNED`]); expect(await missions(app)).toHaveLength(12);
});
scenario({ id: "X-03", role: "Deux managers", timeout: 150_000, expected: "Un manager publie pendant que l'autre modifie : l'enregistrement tardif est refusé clairement, aucune mission publiée n'est changée." }, "Deux managers sur le même planning : l'un publie, l'autre enregistre", async (app) => {
  app.allowed.push(/4\d\d PATCH/, /4\d\d POST .*evaluate/, /4\d\d GET .*drafts/); const a = await editor(app); await a.generate(); const page = await app.as("Marc", "/app/m/planning/v2?tab=generate"); const b = await new Editor(page).open(["2027-03"]).then((x) => x.reopen()); await b.select(b.row(MON)); await b.set("Instrumentiste", /Iris/); await a.deploy();
  const before = await app.sql("SELECT * FROM mission ORDER BY id"); await b.button("Enregistrer les modifications").click(); await page.waitForTimeout(1200); await app.shot(page, "enregistrement-tardif"); await expect(page.getByText(/Request failed|status code/)).toHaveCount(0); expect(await app.sql("SELECT * FROM mission ORDER BY id")).toEqual(before);
});
scenario({ id: "X-04", role: "Manager, administrateur", timeout: 150_000, expected: "L'instrumentiste dont l'affiliation est retirée n'est pas publiée en silence : la publication est refusée ou la ligne est signalée." }, "Affiliation retirée entre construction et publication", async (app) => {
  app.allowed.push(/409 POST .*deploy/); const e = await editor(app); await e.generate(); await app.sql("DELETE FROM site_membership WHERE user_id=? AND site_id=?", [seed.users.Ines, seed.sites.Alpha]);
  await e.button("Déployer le planning").click(); await e.page.waitForTimeout(2500); await app.shot(e.page, "publication"); const ines = await missions(app, "i.firstname='Ines' AND m.status='ASSIGNED'"); expect(ines, "missions publiées pour une instrumentiste qui n'est plus affiliée").toEqual([]);
});
scenario({ id: "X-05", role: "Manager, chirurgien", timeout: 150_000, expected: "La réservation d'un poste libre pendant la construction crée sa propre mission ; le planning construit la compte comme conflit et n'est pas écrasé." }, "Réservation d'un poste libre pendant la construction", async (app) => {
  app.allowed.push(/409 (POST|PATCH)/); const day = await app.one<string>("SELECT DATE_FORMAT(DATE_ADD(CURDATE(), INTERVAL (9 - WEEKDAY(CURDATE())) DAY),'%Y-%m-%d')"); // un mercredi, dans l'horizon des postes libres
  const e = await editor(app, [day.slice(0, 7)]); const r = await app.api("Manon", "POST", "/api/planning/free-posts", { title: "Salle de recette", siteId: seed.sites.Alpha, type: "BLOCK", period: "MATIN", recurrence: { frequency: "WEEKLY", interval: 1, weekdays: [3], anchorDate: day }, startDate: day }); expect(r.status, JSON.stringify(r.body)).toBeLessThan(300);
  await add(e, day, /Beta/, /Bruno/); await expect(e.added("Beta")).not.toContainText(/Conflit/);
  await step("Bruno réserve la salle", async () => { const p = await app.as("Bruno", "/app/s/planning/salles-disponibles"); await p.getByRole("button", { name: "Réserver cette salle" }).first().click(); await p.getByRole("button", { name: "Confirmer la réservation" }).click(); await expect(p.getByText(/Salle réservée/)).toBeVisible(); });
  const taken = await missions(app); expect(taken).toHaveLength(1); await step("Recalculer", async () => { await e.preview(); await app.shot(e.page, "apres-reservation"); });
  await expect(e.added("Beta")).toContainText(/Conflit/); expect((await missions(app)).map(line)).toEqual(taken.map(line));
});
scenario({ id: "X-06", role: "Manager", timeout: 150_000, expected: "Le poste modifié pendant l'édition est signalé ; la modification du manager n'est ni perdue ni appliquée en silence." }, "Configuration source changée pendant l'édition d'un brouillon", async (app) => {
  const e = await editor(app); await e.generate(); await e.select(e.row(MON)); await e.time(0, "09:00"); const other = await app.as("Marc"); const r = await app.api("Marc", "PATCH", `/api/planning/surgeon-posts/${seed.posts.anne}`, { instrumentistId: seed.users.Iris }); expect(r.status, JSON.stringify(r.body)).toBeLessThan(300); await other.close();
  await e.save(); expect((await on(app, MON))[0]).toContain("09:00-13:00 Alpha Anne"); await e.page.goto("/app/m/planning/v2?tab=generate"); await e.open(["2027-03"]); await e.reopen(); await app.shot(e.page, "modele-change"); await expect(e.page.getByText(/Le modèle de planning .* a changé/).first()).toBeVisible(); await expect(e.row(MON)).toContainText("09:00–13:00"); expect(await missions(app)).toHaveLength(12);
});
scenario({ id: "X-07", role: "Manager", expected: "Après un aperçu expiré, « Générer » reste indisponible jusqu'à la fin du recalcul : une nouvelle tentative immédiate aboutit." }, "Nouvelle tentative immédiate après l'expiration de l'aperçu", async (app) => {
  app.allowed.push(/409 POST .*generate/); const e = await editor(app); await app.sql("UPDATE surgeon_schedule_post SET instrumentist_id=? WHERE id=?", [seed.users.Iris, seed.posts.anne]);
  await e.page.route("**/api/planning/v2/preview", async (r) => { await new Promise((k) => setTimeout(k, 1500)); await r.continue(); });
  await e.button(/^Générer/).click(); await expect(e.page.getByText(/a changé depuis la prévisualisation/)).toBeVisible(); await e.button(/^Générer/).click(); await expect(e.button("Déployer le planning")).toBeVisible({ timeout: 15_000 }); expect(await missions(app)).toHaveLength(12);
});
