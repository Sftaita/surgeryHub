// H — Publication du planning et modifications d'un planning publié.
import { expect, scenario, step, seed, choose, combo } from "../lib/recette";
import { Editor, editor, line, missions } from "../lib/construction";
import { clearMail, living, modify, publish, received } from "../lib/publication";

const R = "Manager", MON = "2027-03-01", TUE = "2027-03-02", THU = "2027-03-04";
const on = async (app: any, d: string) => (await missions(app, `DATE(m.start_at)='${d}'`)).map(line);

scenario({ id: "H-01", role: "Manager, chirurgien, instrumentistes", tags: ["cross", "mobile"], expected: "Les missions couvertes passent à « Assignée », les autres à « Ouverte » ; chacun voit ses missions, une seule version active." }, "Publier un planning complet avec des postes ouverts", async (app) => {
  await publish(app);
  const all = await missions(app); expect(all).toHaveLength(12); expect(all.filter((m) => m.status === "ASSIGNED")).toHaveLength(10); expect(all.filter((m) => m.status === "OPEN").map((m) => m.d)).toEqual([THU, "2027-03-18"]);
  expect(await app.sql("SELECT status, COUNT(*) n FROM planning_version GROUP BY status")).toEqual([{ status: "ACTIVE", n: 1 }]);
  await step("Planning publié côté manager", async () => { const rows = await living(app.pages[0].page, "2027-03-01", "2027-03-31"); await expect(rows).toHaveCount(12); });
  await step("Chirurgien", async () => { const p = await app.as("Anne", "/app/s/planning?view=month&date=2027-03-01"); await expect(p.getByText(/Alpha/).first()).toBeVisible(); await expect(p.getByText(/Beta/)).toHaveCount(0); await app.shot(p, "planning-anne"); });
  await step("Instrumentiste", async () => { const p = await app.as("Ines", "/app/i/planning?view=month&date=2027-03-01"); await expect(p.getByText(/Alpha/).first()).toBeVisible(); await app.shot(p, "planning-ines"); });
  await step("Offre ouverte pour les instrumentistes affiliées", async () => { const p = await app.as("Iris", "/app/i/offers"); await expect(p.getByText(/Alpha/).first()).toBeVisible(); });
});
scenario({ id: "H-02", role: R, expected: "Un conflit fait refuser toute la génération avec un message en français : rien n'est créé ni publié." }, "Publication bloquée par un conflit", async (app) => {
  const e = await editor(app); await e.button("Ajouter un poste").click(); await e.date(TUE); await choose(e.panel, /^Site/, /Alpha/); await choose(e.panel, /^Chirurgien/, /Bruno/); await e.button("Ajouter au planning").click(); await e.settled();
  await expect(e.added("Alpha")).toContainText(/Conflit/); app.allowed.push(/409 POST .*generate/); await e.button(/^Générer/).click(); await expect(e.page.getByRole("status").filter({ hasText: /\S/ }).first()).toBeVisible(); await expect(e.page.getByText(/Request failed/)).toHaveCount(0); await app.shot(e.page, "bloque"); expect(await missions(app)).toEqual([]);
});
scenario({ id: "H-03", role: R, pre: "Une mission publiée entre la génération et la publication occupe déjà Iris le 2 mars", expected: "La publication est refusée avec un message en français ; tout reste en brouillon." }, "Conflit apparu entre la génération et la publication", async (app) => {
  app.allowed.push(/409 POST .*deploy/); const e = await editor(app); await e.generate();
  await app.sql("INSERT INTO mission (site_id, surgeon_id, instrumentist_id, created_by_id, type, status, start_at, end_at, schedule_precision, created_at, updated_at) SELECT ?,?,?,created_by_id,type,'ASSIGNED','2027-03-02 08:00:00','2027-03-02 13:00:00',schedule_precision,NOW(),NOW() FROM mission LIMIT 1", [seed.sites.Alpha, seed.users.Anne, seed.users.Iris]);
  await e.button("Déployer le planning").click(); await expect(e.page.getByText(/Déploiement bloqué — 1 conflit/).first()).toBeVisible(); await app.shot(e.page, "refus"); await expect(e.page.getByText(/Request failed/)).toHaveCount(0);
  expect((await missions(app, "m.status='DRAFT'"))).toHaveLength(12); expect(await app.one("SELECT status FROM planning_version")).toBe("DRAFT"); expect(await app.mails()).toEqual([]);
});
scenario({ id: "H-04", role: "Manager, chirurgien", expected: "Avec un chirurgien non affilié (avertissement), la publication aboutit ; le chirurgien voit sa mission et son affiliation ne change pas." }, "Publier avec une affectation exceptionnelle", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.set("Chirurgien", /Carla/); await expect(e.panel.getByText(/non affili|pas affili/i).first()).toBeVisible(); await e.generate(); await e.deploy(); await app.worker();
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Carla Ines ASSIGNED`]); expect(await app.one("SELECT COUNT(*) FROM site_membership WHERE user_id=?", [seed.users.Carla])).toBe(1); expect(await app.one("SELECT COUNT(*) FROM planning_alert")).toBe(0);
  await received(app, "carla", /Planning du/);
  const p = await app.as("Carla", "/app/s/planning?view=month&date=2027-03-01"); await expect(p.getByText(/Alpha/).first()).toBeVisible();
});
scenario({ id: "H-05", role: R, expected: "Un double clic sur « Déployer » n'envoie qu'une publication ; aucun e-mail en double." }, "Double clic sur « Déployer »", async (app) => {
  const e = await editor(app); await e.generate(); await e.button("Déployer le planning").dblclick(); await expect(e.page.getByText(/Planning déployé pour/)).toBeVisible({ timeout: 30_000 }); await app.worker();
  expect([...app.watch(e.page).calls].filter(([k]) => /POST .*v2\/deploy/.test(k)).map(([, n]) => n)).toEqual([1]); expect((await app.mails()).filter((m) => m.to === "anne")).toHaveLength(1); expect(await missions(app)).toHaveLength(12);
});
scenario({ id: "H-06", role: "Deux managers", expected: "Le second manager, dont l'écran est resté sur le brouillon, reçoit un refus en français ; aucun doublon." }, "Deux managers publient le même brouillon", async (app) => {
  app.allowed.push(/4\d\d POST .*deploy/); const a = await editor(app); await a.generate(); const page = await app.as("Marc", "/app/m/planning/v2?tab=generate"); const b = await new Editor(page).open(["2027-03"]).then((x) => x.reopen()); await b.save();
  await a.deploy(); await b.button("Déployer le planning").click(); await page.waitForTimeout(1200); await app.shot(page, "second-manager"); await expect(page.getByText(/Request failed|status code/)).toHaveCount(0);
  await app.worker(); expect(await missions(app)).toHaveLength(12); expect(await app.sql("SELECT status FROM planning_version")).toEqual([{ status: "ACTIVE" }]); expect((await app.mails()).filter((m) => m.to === "anne")).toHaveLength(1);
});
scenario({ id: "H-07", role: R, expected: "L'écran dit ce qui va se passer : si l'envoi des récapitulatifs est débrayable, décocher l'empêche ; sinon aucune case n'est proposée et ils partent." }, "Envoi des PDF à la publication", async (app) => {
  const e = await editor(app); await e.generate(); const box = e.page.getByLabel("Envoyer les PDFs/emails de récapitulatif"); const optional = (await box.count()) > 0; if (optional) await box.uncheck(); await e.deploy(); await app.worker();
  expect(await missions(app, "m.status IN ('ASSIGNED','OPEN')")).toHaveLength(12); expect((await app.mails()).filter((m) => /Planning du/.test(m.subject)).length > 0).toBe(!optional);
});
scenario({ id: "H-08", role: R, expected: "Un nouvel aperçu du mois publié ne propose rien à régénérer sur les missions existantes ; aucune mission publiée n'est modifiée." }, "Nouvelle construction sur un mois publié", async (app) => {
  app.allowed.push(/409 POST .*generate/); const e = await publish(app); const before = await app.sql("SELECT * FROM mission ORDER BY id");
  await e.page.goto("/app/m/planning/v2?tab=generate"); await e.open(["2027-03"]); await e.preview(); await app.shot(e.page, "apercu-publie");
  if (await e.button(/^Générer/).isEnabled()) { await e.button(/^Générer/).click(); await e.page.waitForTimeout(2500); await app.shot(e.page, "apres-generation"); }
  expect(await app.sql("SELECT * FROM mission WHERE status<>'DRAFT' ORDER BY id")).toEqual(before); expect(await missions(app)).toHaveLength(12);
});
scenario({ id: "H-09", role: R, expected: "Publier Avril ne change rien aux missions publiées de Mars." }, "Construire un autre mois", async (app) => {
  const e = await publish(app); const before = await app.sql("SELECT * FROM mission ORDER BY id"); await e.page.goto("/app/m/planning/v2?tab=generate"); await e.open(["2027-04"]); await e.preview(); await e.generate(); await e.deploy();
  expect(await app.sql("SELECT * FROM mission WHERE start_at<'2027-04-01' ORDER BY id")).toEqual(before); expect((await missions(app, "m.start_at>='2027-04-01'")).length).toBeGreaterThan(5);
});
scenario({ id: "H-10", tags: ["cross"], role: R, expected: "Changer l'instrumentiste et l'horaire d'une mission publiée, puis « Redéployer » : une seule mission modifiée, seules les personnes concernées sont prévenues." }, "Modifier un planning publié", async (app) => {
  const e = await publish(app); await clearMail(app); await modify(e.page);
  await e.row(MON).click(); const p = e.page.getByLabel("Début").first(); await p.fill("09:00"); await combo(e.page.locator("body"), /^Instrumentiste/).click(); await e.page.getByRole("option", { name: /Iris/ }).first().click(); await e.button("Redéployer").click();
  await expect(e.page.getByText(/Planning mis à jour — 1 changement/).first()).toBeVisible(); await app.worker();
  expect(await on(app, MON)).toEqual([`${MON} 09:00-13:00 Alpha Anne Iris ASSIGNED`]); expect(await missions(app)).toHaveLength(12);
  expect((await app.mails()).map((m) => m.to).sort()).toEqual(["anne", "ines", "iris"]);
});
scenario({ id: "H-11", role: R, expected: "Quitter la modification d'un planning publié avec des changements non appliqués demande confirmation." }, "Quitter la modification sans redéployer", async (app) => {
  const e = await publish(app); await modify(e.page); await e.row(MON).click(); await e.page.getByLabel("Début").first().fill("09:00"); await e.button("Quitter la modification").click();
  await expect(e.page.getByRole("dialog")).toBeVisible({ timeout: 5000 });
  expect((await missions(app)).filter((m) => m.d === MON).every((m) => m.s !== "09:00"), "rien n'est enregistré avant le redéploiement").toBe(true);
});
scenario({ id: "H-12", role: R, expected: "Annuler une mission publiée : elle passe à « Annulée », l'instrumentiste est libérée, chirurgien et instrumentiste sont prévenus une seule fois." }, "Annuler une mission publiée", async (app) => {
  const e = await publish(app); await clearMail(app); const [{ id }] = await app.sql("SELECT id FROM mission WHERE DATE(start_at)=?", [MON]); await living(e.page, "2027-03-01", "2027-03-31");
  await e.page.getByTestId(`cancel-mission-${id}`).click(); await e.page.getByTestId("reason-program-cancelled").click(); await app.shot(e.page, "annulation"); await e.page.getByTestId("confirm-cancel-mission").click(); await expect(e.page.getByRole("dialog")).toHaveCount(0); await expect(e.page.getByText("Annulé", { exact: true })).toBeVisible(); await app.worker();
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne à pourvoir CANCELLED`]); expect((await app.mails()).map((m) => m.to).sort()).toEqual(["anne", "ines"]);
});
scenario({ id: "H-13", role: R, expected: "Changer d'instrumentiste depuis le planning publié : ancienne et nouvelle instrumentistes et chirurgien prévenus ; une seule mission." }, "Remplacer l'instrumentiste après publication", async (app) => {
  const e = await publish(app); await clearMail(app); const [{ id }] = await app.sql("SELECT id FROM mission WHERE DATE(start_at)=?", [MON]); const rows = await living(e.page, "2027-03-01", "2027-03-31");
  await rows.filter({ has: e.page.getByTestId(`cancel-mission-${id}`) }).getByRole("button", { name: "Changer d'instrumentiste" }).click(); await e.page.getByTestId(`candidate-${seed.users.Iris}`).click(); await app.shot(e.page, "remplacement"); await e.page.getByTestId("confirm-reassignment").click(); await expect(e.page.getByTestId("change-instrumentist-done")).toBeVisible(); await app.worker();
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne Iris ASSIGNED`]); expect((await app.mails()).map((m) => m.to).sort()).toEqual(["anne", "ines", "iris"]);
});
scenario({ id: "H-14", role: R, expected: "« Remettre au pool » ouvre la mission, sans la dupliquer." }, "Remettre une mission au pool", async (app) => {
  const e = await publish(app); const [{ id }] = await app.sql("SELECT id FROM mission WHERE DATE(start_at)=?", [MON]); const rows = await living(e.page, "2027-03-01", "2027-03-31");
  await rows.filter({ has: e.page.getByTestId(`cancel-mission-${id}`) }).getByRole("button", { name: "Remettre au pool" }).click(); await e.page.getByRole("dialog").getByRole("button", { name: /Remettre au pool|Confirmer/ }).click(); await expect(e.page.getByText("Mission remise au pool")).toBeVisible();
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne à pourvoir OPEN`]);
});
scenario({ id: "H-15", role: R, expected: "« Supprimer ce mois » annule toutes les missions après confirmation ; le mois redevient générable sans toucher aux postes." }, "Annuler tout un mois publié", async (app) => {
  const e = await publish(app); await modify(e.page); await e.button("Supprimer ce mois").click(); await e.button("Confirmer la suppression").click(); await expect(e.page.getByText(/12 mission\(s\) annulée/)).toBeVisible();
  expect(await missions(app, "m.status='CANCELLED'")).toHaveLength(12); expect(await app.one("SELECT COUNT(*) FROM surgeon_schedule_post WHERE active=1")).toBe(3);
});
scenario({ id: "H-16", role: R, expected: "Un poste ponctuel et un retrait faits en construction sont publiés tels quels ; un nouvel aperçu ne remet pas l'occurrence retirée." }, "Publier un planning avec ajout et retrait", async (app) => {
  const e = await editor(app); await e.remove(e.row(TUE)); await e.button("Ajouter un poste").click(); await e.date("2027-03-03"); await choose(e.panel, /^Site/, /Alpha/); await choose(e.panel, /^Chirurgien/, /Anne/); await choose(e.panel, /^Instrumentiste/, /Ines/); await e.button("Ajouter au planning").click(); await e.settled(); await e.generate(); await e.deploy();
  expect(await on(app, TUE)).toEqual([]); expect(await on(app, "2027-03-03")).toEqual(["2027-03-03 08:00-13:00 Alpha Anne Ines ASSIGNED"]);
  await e.page.goto("/app/m/planning/v2?tab=generate"); await e.open(["2027-03"]); await e.preview(); await app.shot(e.page, "nouvel-apercu"); await expect(e.row(TUE)).toContainText("Retiré"); expect(await missions(app)).toHaveLength(12);
});
scenario({ id: "H-17", role: "Manager, instrumentiste", expected: "Avant publication, ni l'instrumentiste ni le chirurgien ne voient le brouillon ; le manager en est averti dans le planning publié." }, "Brouillon invisible avant publication", async (app) => {
  const e = await editor(app); await e.generate(); await e.page.goto("/app/m/planning/living"); await e.page.getByLabel("Du", { exact: true }).fill("2027-03-01"); await e.page.getByLabel("Au", { exact: true }).fill("2027-03-31"); await e.page.getByRole("button", { name: "Charger le planning" }).click(); await expect(e.page.getByTestId("schedule-draft-notice")).toBeVisible();
  const i = await app.as("Ines", "/app/i/planning?view=month&date=2027-03-01"); await i.waitForTimeout(1500); await expect(i.getByText(/Alpha/)).toHaveCount(0); const s = await app.as("Anne", "/app/s/planning?view=month&date=2027-03-01"); await s.waitForTimeout(1500); await expect(s.getByText(/Alpha/)).toHaveCount(0);
  expect(await app.sql("SELECT DISTINCT status FROM planning_version")).toEqual([{ status: "DRAFT" }]); expect(await app.one("SELECT COUNT(*) FROM notification_event")).toBe(0);
});
