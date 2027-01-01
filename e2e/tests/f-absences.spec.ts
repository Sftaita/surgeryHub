import { choose, expect, scenario, step } from "../lib/recette";
import { Editor, editor, line, missions } from "../lib/construction";
import { ABS, ALERTS, MON, MON2, THU, TUE, absences, absent, be, dialog, generated, mailsTo, managerAbsence, managerRooms, notifs, published, replacedBy, room, roomRow, rooms, selfAbsence, slotAt, slots, toast } from "../lib/fgl";
import type { App } from "../lib/recette";

const M = "Manager", S = "Chirurgien", I = "Instrumentiste";
const on = async (app: App, d: string) => (await missions(app, `DATE(m.start_at)='${d}'`)).map(line);
const noRoom = async (app: App, d: string) => {
  expect(await slots(app, `s.occurrence_date='${d}' AND s.status<>'WITHDRAWN'`)).toEqual([]);
  const b = await app.as("Bruno"); await expect(await rooms(b)).toHaveCount(0);
  const m = await app.as("Marc"); await expect(await managerRooms(m)).toHaveCount(0);
};

// ── Avant génération ─────────────────────────────────────────────────────────
scenario({ id: "F-01", role: M, expected: "Une absence d'un jour d'Anne neutralise sa seule occurrence du 1er mars : pas de mission ce jour-là, salle proposée à Bruno (Alpha), invisible pour Carla (Beta).", tags: ["cross"] }, "Absence d'un jour du chirurgien avant génération", async (app) => {
  const p = await app.as("Manon", ABS);
  await step("Encoder l'absence", async () => { await (await managerAbsence(p, "Anne", { from: MON, to: MON }, "Congrès")).click(); await toast(p, "Absence enregistrée"); const row = p.getByRole("row").filter({ hasText: "Anne Recette" }); await expect(row).toContainText("1 jour"); await expect(row).toContainText(be(MON)); await expect(row).toContainText("Congrès"); });
  await step("Générer le planning", async () => { const e = new Editor(p); await e.open(["2027-03"]); await e.preview(); await e.generate(); expect(await on(app, MON)).toEqual([]); expect(await on(app, MON2)).toHaveLength(1); expect(await missions(app)).toHaveLength(11); });
  await step("Salle libérée", async () => {
    const s = await slotAt(app, MON); const b = await app.as("Bruno"); await expect(await rooms(b)).toHaveCount(1); await expect(room(b, s.id)).toContainText("Alpha — 08:00–13:00"); await expect(room(b, s.id)).toContainText(/Anne.*absent/);
    const c = await app.as("Carla"); await expect(await rooms(c)).toHaveCount(0);
    await managerRooms(p); await expect(roomRow(p, s.id)).toContainText(/Libérée par .*Anne/); await expect(roomRow(p, s.id)).toContainText("Disponible");
  });
});
scenario({ id: "F-02", role: M, expected: "Du 1er au 9 mars, les deux lundis d'Anne sont neutralisés et deux salles sont libérées ; les postes de Bruno ne bougent pas." }, "Absence de plusieurs jours avant génération", async (app) => {
  const p = await app.as("Manon", ABS); await (await managerAbsence(p, "Anne", { from: MON, to: "2027-03-09" })).click(); await toast(p, "Absence enregistrée"); await expect(p.getByRole("row").filter({ hasText: "Anne Recette" })).toContainText("9 jours");
  const e = new Editor(p); await e.open(["2027-03"]); await e.preview(); await e.generate();
  expect([...(await on(app, MON)), ...(await on(app, MON2))]).toEqual([]); expect(await on(app, TUE)).toHaveLength(1); expect(await missions(app)).toHaveLength(10); expect((await slots(app)).map((s) => s.d)).toEqual([MON, MON2]);
});
scenario({ id: "F-03", role: M, expected: "En jours isolés, seuls les jours gardés dans la liste sont enregistrés ; le jour retiré avant l'enregistrement ne l'est pas." }, "Jours isolés, retrait d'un seul jour avant d'enregistrer", async (app) => {
  const p = await app.as("Manon", ABS); const save = await managerAbsence(p, "Anne", [MON, MON2, "2027-03-15"]);
  await dialog(p).locator(".MuiChip-root").filter({ hasText: be(MON2) }).locator("svg").click(); await dialog(p).getByLabel("Ajouter une date").fill("2027-03-15"); await save.click(); await toast(p, "2 absences enregistrées");
  expect(await absences(app, "Anne")).toEqual([`${MON}→${MON}`, "2027-03-15→2027-03-15"]);
});
scenario({ id: "F-04", role: M, expected: "Absence d'Ines avant génération : la mission du 1er mars est créée à pourvoir, celle du 8 garde Ines ; aucune salle n'est libérée." }, "Absence de l'instrumentiste avant génération", async (app) => {
  const p = await app.as("Manon", ABS); await (await managerAbsence(p, "Ines", { from: MON, to: MON })).click(); await toast(p, "Absence enregistrée");
  const e = new Editor(p); await e.open(["2027-03"]); await e.preview(); await expect(e.row(MON)).not.toContainText("Ines"); await e.generate();
  expect([...(await on(app, MON)), ...(await on(app, MON2))]).toEqual([`${MON} 08:00-13:00 Alpha Anne à pourvoir DRAFT`, `${MON2} 08:00-13:00 Alpha Anne Ines DRAFT`]); expect(await slots(app)).toEqual([]);
});
scenario({ id: "F-05", role: S, expected: "Absence supprimée avant génération : l'occurrence revient dans le planning, et la salle n'est plus à prendre." }, "Annulation d'une absence avant génération", async (app) => {
  app.allowed.push(/409 POST .*take-over/); const p = await app.as("Anne", "/app/s/absences"); const d = await selfAbsence(p, MON); await d.getByRole("button", { name: "Créer l'absence" }).click(); await toast(p, "Absence enregistrée"); const s = await slotAt(app, MON);
  await p.getByRole("button", { name: "Supprimer", exact: true }).click(); await dialog(p).getByRole("button", { name: "Supprimer", exact: true }).click(); await toast(p, "Absence supprimée"); expect(await absences(app, "Anne")).toEqual([]);
  await step("Bruno ne peut plus prendre la salle", async () => { const b = await app.as("Bruno"); await rooms(b); const card = room(b, s.id); await card.getByRole("button", { name: "Reprendre cette salle" }).click(); await dialog(b).getByRole("button", { name: "Reprendre la salle" }).click(); await toast(b, /n'est plus absent ce jour-là/); });
  const m = await app.as("Manon"); const e = new Editor(m); await e.open(["2027-03"]); await e.preview(); await e.generate(); expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne Ines DRAFT`]);
});

// ── Brouillon ────────────────────────────────────────────────────────────────
scenario({ id: "F-06", role: S, expected: "Absence d'Anne sur un brouillon : la mission reste en brouillon, une alerte prévient le manager, et le déploiement n'attribue pas la mission à une absente." }, "Absence du chirurgien après génération", async (app) => {
  await generated(app); const p = await app.as("Anne", "/app/s/absences"); const d = await selfAbsence(p, MON); await d.getByRole("button", { name: "Créer l'absence" }).click(); await toast(p, /Absence enregistrée/); expect((await on(app, MON))[0]).toMatch(/Anne Ines DRAFT/);
  const m = await app.as("Manon", ALERTS); await step("Alerte manager", async () => { await expect(m.getByText("Absence chirurgien").first()).toBeVisible(); await expect(m.getByText(/Anne.* absent le 1(er)? mars/).first()).toBeVisible(); });
  await step("Déployer", async () => { const e = new Editor(m); await e.open(["2027-03"]); await e.reopen(); await e.save(); await e.deploy(); expect((await on(app, MON)).filter((l) => !/CANCELLED/.test(l))).toEqual([]); expect((await on(app, MON2))[0]).toMatch(/Anne Ines ASSIGNED/); });
});
scenario({ id: "F-07", role: M, expected: "Absence d'Ines sur un brouillon : le déploiement est refusé tant qu'elle reste affectée, avec une explication ; remplacée par Iris, il passe." }, "Absence de l'instrumentiste après génération", async (app) => {
  app.allowed.push(/409 POST .*deploy/); await generated(app); const m = await app.as("Manon", ABS); await (await managerAbsence(m, "Ines", { from: MON, to: MON })).click(); await toast(m, "Absence enregistrée");
  const e = new Editor(m); await e.open(["2027-03"]); await e.reopen(); await expect(e.row(MON)).toContainText("Conflit"); await e.select(e.row(MON)); await expect(e.panel).toContainText(/absen|congé/i);
  await step("Déploiement refusé", async () => { await e.save(); await e.button("Déployer le planning").click(); await expect(m.getByRole("heading", { name: /Déploiement bloqué/ })).toBeVisible(); });  await expect(m.getByText(/absent/i).first()).toBeVisible(); expect(await missions(app, "m.status<>'DRAFT'")).toEqual([]);
  await m.keyboard.press("Escape"); await m.reload(); await e.open(["2027-03"]); await e.reopen(); await e.select(e.row(MON)); await e.set("Instrumentiste", /Iris/); await e.save(); await e.deploy(); expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne Iris ASSIGNED`]);
});

// ── Après publication ────────────────────────────────────────────────────────
scenario({ id: "F-08", role: S, expected: "Anne voit l'impact avant d'enregistrer ; sa mission publiée est annulée, Ines et les managers sont prévenus, la salle est proposée. L'absence supprimée, la mission revient avec Ines.", tags: ["mobile", "cross"] }, "Absence du chirurgien après publication, puis annulation", async (app) => {
  await published(app); const p = await app.as("Anne", "/app/s/absences"); const d = await selfAbsence(p, MON); await expect(d.getByText(/1 mission est déjà planifiée/)).toBeVisible(); await d.getByRole("button", { name: "Créer l'absence" }).click(); await toast(p, /1 mission du planning est concernée, le manager en a été informé/);
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne à pourvoir CANCELLED`]); const s = await slotAt(app, MON); expect(s.status).toBe("AVAILABLE");
  await step("Notifications", async () => { await app.worker(); expect(await notifs(app, "ABSENCE_MISSION_CANCELLED")).toEqual(["Ines"]); expect(await notifs(app, "ABSENCE_IMPACT_SUMMARY")).toEqual(["Ada", "Manon", "Marc"]); expect((await mailsTo(app, "Ines")).some((m) => /annul/i.test(m.subject))).toBe(true); const c = await app.as("Ines", "/app/i/notifications"); await expect(c.getByText(/annul/i).first()).toBeVisible(); });
  await step("Supprimer l'absence", async () => { await p.getByRole("button", { name: "Supprimer", exact: true }).click(); await dialog(p).getByRole("button", { name: "Supprimer", exact: true }).click(); await toast(p, "Absence supprimée"); });
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne Ines ASSIGNED`]); await app.worker(); expect(await notifs(app, "MISSION_RESTORED")).toContain("Ines");
});
scenario({ id: "F-09", role: S, expected: "Une période raccourcie restaure la mission sortie de l'absence ; rallongée, elle l'annule de nouveau." }, "Modification d'une absence après publication", async (app) => {
  await published(app); const p = await app.as("Anne", "/app/s/absences"); let d = await selfAbsence(p, MON, "2027-03-09"); await expect(d.getByText("9 jours")).toBeVisible(); await d.getByRole("button", { name: "Créer l'absence" }).click(); await toast(p, /2 missions/); expect((await missions(app, "m.status='CANCELLED'")).map((m) => m.d)).toEqual([MON, MON2]);
  await step("Raccourcir", async () => { await p.getByRole("button", { name: "Modifier" }).click(); await dialog(p).getByLabel("Au", { exact: true }).fill("2027-03-05"); await dialog(p).getByRole("button", { name: "Enregistrer" }).click(); await toast(p, "Absence modifiée"); expect((await on(app, MON2))[0]).toMatch(/Anne Ines ASSIGNED/); expect((await on(app, MON))[0]).toMatch(/CANCELLED/); });
  await step("Rallonger", async () => { await p.getByRole("button", { name: "Modifier" }).click(); await dialog(p).getByLabel("Au", { exact: true }).fill("2027-03-08"); await dialog(p).getByRole("button", { name: "Enregistrer" }).click(); await expect(p.getByRole("dialog")).toHaveCount(0); await expect.poll(async () => (await on(app, MON2))[0]).toMatch(/CANCELLED/); });
  expect(await absences(app, "Anne")).toEqual([`${MON}→${MON2}`]);
});
scenario({ id: "F-10", role: I, expected: "Absence d'Ines après publication : sa mission passe au pool, Iris la reçoit en offre et Anne est prévenue ; l'absence supprimée, Ines retrouve sa mission.", tags: ["mobile"] }, "Absence de l'instrumentiste après publication, puis annulation", async (app) => {
  await published(app); const p = await app.as("Ines", "/app/i/absences"); const d = await selfAbsence(p, MON); await d.getByRole("button", { name: "Créer l'absence" }).click(); await toast(p, /1 mission du planning/); expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne à pourvoir OPEN`]); expect(await slots(app)).toEqual([]);
  await app.worker(); expect(await notifs(app, "ABSENCE_SURGEON_MISSION_OPENED")).toEqual(["Anne"]);
  await step("Offre visible pour Iris", async () => { const i = await app.as("Iris", "/app/i/offers"); await expect(i.getByRole("button", { name: "Prendre la mission" })).toHaveCount(3); });
  await p.getByRole("button", { name: "Supprimer", exact: true }).click(); await dialog(p).getByRole("button", { name: "Supprimer", exact: true }).click(); await toast(p, "Absence supprimée"); expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Anne Ines ASSIGNED`]);
});
scenario({ id: "F-11", role: I, expected: "Si Iris a pris la mission entre-temps, la fin de l'absence d'Ines ne la lui retire pas." }, "Remplacement après publication, puis fin de l'absence", async (app) => {
  await published(app); const p = await app.as("Ines", "/app/i/absences"); const d = await selfAbsence(p, MON); await d.getByRole("button", { name: "Créer l'absence" }).click(); await toast(p, /1 mission/); await app.worker();
  const i = await app.as("Iris", "/app/i/offers"); await i.getByRole("button", { name: "Prendre la mission" }).first().click(); await toast(i, /Mission attribuée/); expect((await on(app, MON))[0]).toMatch(/Iris ASSIGNED/);
  await p.getByRole("button", { name: "Supprimer", exact: true }).click(); await dialog(p).getByRole("button", { name: "Supprimer", exact: true }).click(); await toast(p, "Absence supprimée"); expect((await on(app, MON))[0]).toMatch(/Iris ASSIGNED/);
});
scenario({ id: "F-12", role: I, expected: "Absente du 3 au 5 mars, Iris veut prendre la mission du 4 : elle retire seulement ce jour, l'absence devient 3 et 5 mars, puis la mission lui est attribuée.", tags: ["mobile"] }, "Retirer un seul jour d'une période d'absence", async (app) => {
  app.allowed.push(/409 POST .*claim/); await published(app); await absent(app, "Iris", "2027-03-03", "2027-03-05"); const p = await app.as("Iris", "/app/i/offers"); await p.getByRole("button", { name: "Prendre la mission" }).first().click();
  await expect(dialog(p)).toContainText("Impossible de prendre cette mission"); await expect(dialog(p)).toContainText(/du 3 mars au 5 mars 2027/); await dialog(p).getByRole("button", { name: "Retirer uniquement le 4 mars" }).click(); await toast(p, /Absence retirée pour le 4 mars/); expect(await absences(app, "Iris")).toEqual(["2027-03-03→2027-03-03", "2027-03-05→2027-03-05"]);
  expect((await on(app, THU))[0]).toMatch(/OPEN/); await p.getByRole("button", { name: "Prendre la mission" }).first().click(); await toast(p, /Mission attribuée/); expect((await on(app, THU))[0]).toMatch(/Bruno Iris ASSIGNED/);
});
scenario({ id: "F-13", role: S, expected: "Deux absences couvrent le même jour : supprimer la première ne rétablit pas la mission, supprimer la seconde la rétablit." }, "Absences qui se chevauchent", async (app) => {
  await published(app); await absent(app, "Anne", MON, "2027-03-03"); await absent(app, "Anne", MON); const p = await app.as("Manon", ABS); const rows = p.getByRole("row").filter({ hasText: "Anne Recette" }); await expect(rows).toHaveCount(2);
  await rows.filter({ hasText: "3 jours" }).getByRole("button", { name: "Supprimer" }).click(); await toast(p, "Absence supprimée"); await expect(rows).toHaveCount(1); await expect.poll(() => absences(app, "Anne")).toEqual([`${MON}→${MON}`]); expect((await on(app, MON))[0]).toMatch(/CANCELLED/);
  await rows.getByRole("button", { name: "Supprimer" }).click(); await expect(rows).toHaveCount(0); await expect.poll(async () => (await on(app, MON))[0]).toMatch(/Anne Ines ASSIGNED/);
});

// ── Remplaçant dans l'éditeur (D-198) ────────────────────────────────────────
scenario({ id: "F-14", role: M, expected: "Le 1er mars est donné à Bruno dans l'éditeur ; quand Anne s'absente ensuite, la salle n'est proposée à personne et la mission de Bruno ne bouge pas.", tags: ["cross"] }, "Absence du chirurgien initial déjà remplacé (brouillon)", async (app) => {
  const e = await editor(app); await e.select(e.row(MON)); await e.set("Chirurgien", /Bruno/); await e.generate();
  const p = await app.as("Anne", "/app/s/absences"); const d = await selfAbsence(p, MON); await expect(d.getByText("Aucune mission prévue pendant cette absence.", { exact: false })).toBeVisible(); await d.getByRole("button", { name: "Créer l'absence" }).click(); await toast(p, /Absence enregistrée/);
  expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Bruno Ines DRAFT`]); await noRoom(app, MON);
  await step("Puis publication", async () => { await e.page.reload(); await e.open(["2027-03"]); await e.reopen(); await e.save(); await e.deploy(); expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Bruno Ines ASSIGNED`]); expect(await slots(app)).toEqual([]); });
});
scenario({ id: "F-15", role: S, expected: "Même règle après publication : la salle tenue par Bruno n'est jamais proposée comme libre et sa mission est maintenue. Une absence plus longue libère seulement le lundi suivant." }, "Absence du chirurgien initial déjà remplacé (publié)", async (app) => {
  await published(app, [replacedBy("Bruno")]); expect((await on(app, MON))[0]).toMatch(/Bruno Ines ASSIGNED/); const p = await app.as("Anne", "/app/s/absences"); let d = await selfAbsence(p, MON); await d.getByRole("button", { name: "Créer l'absence" }).click(); await toast(p, /Absence enregistrée/); expect((await on(app, MON))[0]).toMatch(/Bruno Ines ASSIGNED/); await noRoom(app, MON);
  await p.getByRole("button", { name: "Modifier" }).click(); await dialog(p).getByRole("button", { name: "Période" }).click(); await dialog(p).getByLabel("Au", { exact: true }).fill(MON2); await dialog(p).getByRole("button", { name: "Enregistrer" }).click(); await toast(p, "Absence modifiée"); expect((await slots(app)).map((s) => s.d)).toEqual([MON2]); expect((await on(app, MON))[0]).toMatch(/Bruno Ines ASSIGNED/);
});
scenario({ id: "F-16", role: S, expected: "Bruno, remplaçant au 1er mars, s'absente après publication : sa mission est annulée et Ines prévenue ; l'absence supprimée, la mission lui revient, jamais à Anne." }, "Absence du chirurgien remplaçant après publication", async (app) => {
  await published(app, [replacedBy("Bruno")]); const p = await app.as("Bruno", "/app/s/absences"); const d = await selfAbsence(p, MON); await d.getByRole("button", { name: "Créer l'absence" }).click(); await toast(p, /1 mission du planning/); expect((await on(app, MON))[0]).toMatch(/Bruno .* CANCELLED/); await app.worker(); expect(await notifs(app, "ABSENCE_MISSION_CANCELLED")).toEqual(["Ines"]);
  await p.getByRole("button", { name: "Supprimer", exact: true }).click(); await dialog(p).getByRole("button", { name: "Supprimer", exact: true }).click(); await toast(p, "Absence supprimée"); expect(await on(app, MON)).toEqual([`${MON} 08:00-13:00 Alpha Bruno Ines ASSIGNED`]);
});
scenario({ id: "F-17", role: M, expected: "Bruno, remplaçant sur un brouillon, s'absente : l'alerte apparaît, l'éditeur signale l'absence, et le planning publié ne contient aucune mission active au nom d'un absent." }, "Absence du chirurgien remplaçant après génération", async (app) => {
  app.allowed.push(/409 POST .*deploy/); await generated(app, [replacedBy("Bruno")]); await absent(app, "Bruno", MON); const m = await app.as("Manon", ALERTS); await expect(m.getByText("Absence chirurgien").first()).toBeVisible();
  const e = new Editor(m); await e.open(["2027-03"]); await e.reopen(); await e.select(e.row(MON)); await expect(e.panel).toContainText(/absen|congé/i); await e.save(); await e.button("Déployer le planning").click(); await e.settled(); await m.waitForTimeout(3000); expect((await missions(app, `DATE(m.start_at)='${MON}' AND m.status IN ('OPEN','ASSIGNED')`)).map(line)).toEqual([]);
});
scenario({ id: "F-18", role: M, expected: "Anne est absente avant la génération et sa salle est déjà proposée : l'éditeur montre « Chirurgien absent » et ne permet pas de donner aussi cette occurrence à un autre." }, "Occurrence dont la salle est déjà libérée", async (app) => {
  await absent(app, "Anne", MON); const e = await editor(app); await expect(e.row(MON)).toContainText("Chirurgien absent"); await e.select(e.row(MON)); await expect(e.panel).toContainText("Chirurgien absent"); await expect(e.panel.getByRole("combobox")).toHaveCount(0);
  await e.generate(); expect(await on(app, MON)).toEqual([]); expect((await slotAt(app, MON)).status).toBe("AVAILABLE");
});
scenario({ id: "F-23", role: "Manager et chirurgien", expected: "Manon donne le 1er mars à Bruno mais Anne s'absente avant l'enregistrement : la salle est déjà proposée, l'éditeur bloque la génération avec cette modification et explique pourquoi ; elle n'est jamais occupée deux fois." }, "Absence encodée pendant que le manager remplace le chirurgien", async (app) => {
  app.allowed.push(/4\d\d POST .*generate/); const e = await editor(app); await e.select(e.row(MON)); await e.set("Chirurgien", /Bruno/); await absent(app, "Anne", MON); expect((await slotAt(app, MON)).status).toBe("AVAILABLE");
  await e.button(/^Générer (les missions|avec modifications)$/).click(); await expect(e.page.getByText(/1 modification à revoir/)).toBeVisible(); await expect(e.page.getByText(/Anne Recette est désormais absent/)).toBeVisible(); await expect(e.button("Générer avec modifications")).toBeDisabled(); expect(await on(app, MON)).toEqual([]);
});

scenario({ id: "F-24", role: M, expected: "Anne est absente, sa salle est proposée. Le manager suit le conseil de l'éditeur et ajoute un poste ponctuel pour Bruno, même site et mêmes heures : l'éditeur le prévient que la salle libérée est toujours proposée aux chirurgiens (règle D-198 : une salle occupée par un remplaçant n'est pas proposée comme libre)." }, "Poste ponctuel du remplaçant alors que la salle libérée est proposée", async (app) => {
  await absent(app, "Anne", MON); const e = await editor(app); await e.select(e.row(MON)); await e.button("Ajouter un poste ce jour-là").click(); await choose(e.panel, /^Site/, /Alpha/); await choose(e.panel, /^Chirurgien/, /Bruno/); await e.button("Ajouter au planning").click(); await e.settled(); await e.select(e.added(/Alpha/));
  const s = await slotAt(app, MON); expect(s.status).toBe("AVAILABLE"); await expect(e.panel.getByText(/Une salle libre est proposée aux chirurgiens sur ce site ce jour-là/)).toBeVisible();
});

// ── Limites ──────────────────────────────────────────────────────────────────
scenario({ id: "F-19", role: S, expected: "Une fin avant le début est refusée avec un message ; rien n'est enregistré.", tags: ["mobile"] }, "Période d'absence inversée", async (app) => {
  const p = await app.as("Anne", "/app/s/absences"); const d = await selfAbsence(p, MON2, MON); await expect(d.getByText("La date de fin doit être postérieure ou égale à la date de début.")).toBeVisible(); await expect(d.getByRole("button", { name: "Créer l'absence" })).toBeDisabled(); expect(await absences(app, "Anne")).toEqual([]);
});
scenario({ id: "F-20", role: M, expected: "Une période inversée est refusée aussi sur l'écran manager, rien n'est enregistré, et le message parle de la date de fin en français, sans nom de champ technique." }, "Période inversée côté manager", async (app) => {
  app.allowed.push(/4\d\d POST .*absences/); const p = await app.as("Manon", ABS); const b = await managerAbsence(p, "Anne", { from: MON2, to: MON }); await b.click(); await p.waitForTimeout(1500); expect(await absences(app, "Anne")).toEqual([]); await expect(p.getByText(/date de fin|postérieure/i).first()).toBeVisible();
});
scenario({ id: "F-21", role: M, expected: "Un double clic n'enregistre qu'une absence." }, "Double clic sur l'enregistrement d'une absence (manager)", async (app) => {
  const m = await app.as("Manon", ABS); await (await managerAbsence(m, "Anne", { from: MON, to: MON })).dblclick(); await toast(m, "Absence enregistrée"); await m.waitForTimeout(1000); expect(await absences(app, "Anne")).toEqual([`${MON}→${MON}`]);
});
scenario({ id: "F-22", role: S, expected: "Un double clic n'enregistre qu'une absence.", tags: ["mobile"] }, "Double clic sur l'enregistrement de sa propre absence", async (app) => {
  const p = await app.as("Bruno", "/app/s/absences"); const d = await selfAbsence(p, TUE); await d.getByRole("button", { name: "Créer l'absence" }).dblclick(); await toast(p, /Absence enregistrée/); await p.waitForTimeout(1000); expect(await absences(app, "Bruno")).toEqual([`${TUE}→${TUE}`]);
});
