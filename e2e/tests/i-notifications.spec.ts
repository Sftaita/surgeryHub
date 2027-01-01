// I — Notifications et e-mails du planning (construction, publication, modifications).
import { expect, scenario, step, seed, choose } from "../lib/recette";
import { editor } from "../lib/construction";
import { clearMail, living, modify, publish, received } from "../lib/publication";

scenario({ id: "I-01", role: "Manager", expected: "Aperçu, conflits, génération, enregistrement et suppression du brouillon n'envoient ni e-mail ni notification, y compris aux managers." }, "Silence pendant toute la construction", async (app) => {
  const e = await editor(app); await e.button("Ajouter un poste").click(); await e.date("2027-03-02"); await choose(e.panel, /^Site/, /Alpha/); await choose(e.panel, /^Chirurgien/, /Bruno/); await e.button("Ajouter au planning").click(); await e.settled(); await expect(e.added("Alpha")).toContainText(/Conflit/); await app.expectSilence();
  await e.select(e.added("Alpha")); await e.set("Chirurgien", /Anne/); await e.generate(); await app.expectSilence(); await e.select(e.row("2027-03-01")); await e.set("Instrumentiste", /Iris/); await e.save(); await app.worker(); await app.expectSilence();
  expect(await app.one("SELECT COUNT(*) FROM planning_alert")).toBe(0);
  await e.button("Supprimer le brouillon").first().click(); await e.page.getByRole("dialog").getByRole("button", { name: "Supprimer le brouillon" }).click(); await expect(e.page.getByRole("dialog")).toHaveCount(0); await app.worker(); await app.expectSilence();
});
scenario({ id: "I-02", role: "Manager", expected: "Chaque chirurgien et chaque instrumentiste du planning reçoit un seul récapitulatif ; le manager reçoit le planning global ; personne d'autre n'est prévenu à tort." }, "Destinataires de la publication", async (app) => {
  await publish(app); const all = await app.mails(); const recap = all.filter((m) => /Planning du|déploi/i.test(m.subject));
  expect(recap.map((m) => m.to).sort()).toEqual(["anne", "bruno", "ines", "iris", "manon"]); expect(recap.every((m) => m.attachments === 1)).toBe(true);
  const others = all.filter((m) => !recap.includes(m)); expect(others.filter((m) => ["denis", "carla", "ivan", "marc"].includes(m.to))).toEqual([]);
  expect(new Set(all.map((m) => `${m.to}|${m.subject}`)).size, "aucun doublon").toBe(all.length);
  const m = await received(app, "anne", /Planning du 01\/03\/2027 au 31\/03\/2027/); expect(m.html).toContain("Anne"); expect(m.html).not.toMatch(/\{\{|undefined|null/);
});
scenario({ id: "I-03", role: "Manager, instrumentiste", expected: "La notification apparaît dans le centre de l'instrumentiste et son ouverture mène à un écran valide." }, "Notification de publication dans l'application", async (app) => {
  await publish(app); const p = await app.as("Ines", "/app/i/notifications"); const n = p.getByText(/planning/i).first(); await expect(n).toBeVisible(); await app.shot(p, "centre"); await n.click(); await p.waitForTimeout(1000); await expect(p.getByText(/introuvable|Accès refusé/i)).toHaveCount(0);
  expect(await app.one("SELECT status FROM planning_version")).toBe("ACTIVE"); expect(await app.one("SELECT COUNT(*) FROM notification_event WHERE user_id=?", [seed.users.Ines])).toBeGreaterThan(0);
});
scenario({ id: "I-04", role: "Manager", expected: "Le récapitulatif de modification dit ce qui change, avec les bonnes heures, avant et après." }, "Contenu d'une modification publiée", async (app) => {
  const e = await publish(app); await clearMail(app); await modify(e.page); await e.row("2027-03-01").click(); await e.page.getByLabel("Début").first().fill("09:00"); await e.button("Redéployer").click(); await expect(e.page.getByText(/Planning mis à jour/).first()).toBeVisible(); await app.worker();
  for (const to of ["anne", "ines"]) { const m = await received(app, to, /Modification de votre planning/); expect(m.html).toContain("09:00"); expect(m.html).toMatch(/01\/03\/2027|1(er)? mars/i); expect(m.files).toHaveLength(1); }
  expect((await app.mails()).map((m) => m.to).sort()).toEqual(["anne", "ines"]);
});
scenario({ id: "I-05", role: "Manager", expected: "Redéployer sans changement n'envoie rien." }, "Aucun changement, aucun message", async (app) => {
  const e = await publish(app); await clearMail(app); await modify(e.page); const b = e.button("Redéployer"); if (await b.isEnabled()) { await b.click(); await expect(e.page.getByText("Aucun changement à appliquer").first()).toBeVisible(); } await app.worker(); expect(await app.mails()).toEqual([]);
});
scenario({ id: "I-06", role: "Manager", expected: "« Renvoyer le planning » n'écrit qu'à la personne choisie." }, "Renvoyer un planning à une personne", async (app) => {
  const e = await publish(app); await clearMail(app); await modify(e.page); await e.button("Renvoyer le planning…").click(); await choose(e.page.getByRole("dialog"), /Destinataire/, /Ines/); await e.page.getByRole("dialog").getByRole("button", { name: "Envoyer" }).click(); await expect(e.page.getByText(/Planning renvoyé à/)).toBeVisible(); await app.worker();
  const all = await app.mails(); expect(all.map((m) => m.to)).toEqual(["ines"]); expect(all[0].attachments).toBe(1);
});
scenario({ id: "I-07", role: "Manager", expected: "L'e-mail d'annulation donne la bonne date, les bonnes heures et le site." }, "Contenu d'une annulation", async (app) => {
  const e = await publish(app); await clearMail(app); const [{ id }] = await app.sql("SELECT id FROM mission WHERE DATE(start_at)='2027-03-02'"); await living(e.page, "2027-03-01", "2027-03-31"); await e.page.getByTestId(`cancel-mission-${id}`).click(); await e.page.getByTestId("reason-program-cancelled").click(); await e.page.getByTestId("confirm-cancel-mission").click(); await e.page.waitForTimeout(1500); await app.worker();
  for (const to of ["bruno", "iris"]) { const m = await received(app, to, /annul/i); const t = m.html.replace(/<[^>]+>/g, " "); expect(t).toMatch(/02\/03\/2027|2 mars/i); expect(t).toMatch(/0?8[:h]00/); expect(t).toMatch(/13[:h]00/); expect(t).toContain("Beta"); }
});
scenario({ id: "I-08", role: "Manager", expected: "Le traitement répété de la file après la publication n'envoie rien en double." }, "Aucun envoi en double", async (app) => {
  await publish(app); const n = (await app.mails()).length; await app.worker(); await app.worker(); expect((await app.mails()).length).toBe(n);
  await step("Aucune notification en double en base", async () => expect(await app.sql("SELECT user_id, event_type, channel, COUNT(*) n FROM notification_event GROUP BY user_id, event_type, channel, mission_id, payload HAVING n>1")).toEqual([]));
});
