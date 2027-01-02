import { expect, scenario, seed, step, type App } from "../lib/recette";
import { line, missions } from "../lib/construction";
import { dialog, mailsTo, notifs, ok, room, rooms, selfAbsence, slotAt, slots, toast } from "../lib/fgl";
import { day, mission as openMission } from "../lib/regression";
import type { Page } from "@playwright/test";

const M = "Manager", I = "Instrumentiste", S = "Chirurgien", T = "Mercredi salle 4";
const W1 = "2027-03-03", W2 = "2027-03-10", W3 = "2027-03-17", ALL = [W1, W2, W3];
const weekday = (iso: string) => new Date(`${iso}T12:00:00Z`).getUTCDay() || 7;
/** Poste libre du matin à Alpha ; par défaut les mercredis 3, 10 et 17 mars 2027 (préparation). */
const post = (app: App, o: Record<string, unknown> = {}) => ok(app, "Manon", "POST", "/api/planning/free-posts", { title: T, siteId: seed.sites.Alpha, period: "MATIN", startTime: "08:00", endTime: "13:00", startDate: "2027-03-01", endDate: "2027-03-19", recurrence: { frequency: "WEEKLY", interval: 1, weekdays: [3], anchorDate: "2027-03-01", monthWeeks: [], weekPattern: "EVERY_WEEK" }, ...o });
/** Une seule date, dans `n` jours. */
const soon = (app: App, n: number, o: Record<string, unknown> = {}) => post(app, { startDate: day(n), endDate: day(n), recurrence: { frequency: "WEEKLY", interval: 1, weekdays: [weekday(day(n))], anchorDate: day(n), monthWeeks: [], weekPattern: "EVERY_WEEK" }, ...o });
async function offered(app: App, o: { who?: string; dates?: string[]; accept?: boolean; post?: { id: number } } = {}) {
  const p = o.post ?? await post(app), who = o.who ?? "Ines"; const ids = []; for (const d of o.dates ?? ALL) ids.push((await slotAt(app, d)).id);
  const r = await ok(app, "Manon", "POST", `/api/planning/free-posts/${p.id}/preassignment-offers`, { instrumentistId: seed.users[who], occurrenceIds: ids }); expect(r.skipped).toEqual([]);
  if (o.accept) expect((await ok(app, who, "POST", "/api/me/free-post-preassignments/accept", { ids: r.offered.map((x: { id: number }) => x.id) })).rejected).toEqual([]);
  await app.worker(); return { post: p as { id: number }, ids: r.offered.map((x: { id: number }) => x.id) as number[] };
}
/** « date instrumentiste état motif », lu en base. */
const pre = async (app: App) => (await app.sql("SELECT DATE(s.occurrence_date) d, u.firstname f, p.status s, p.end_reason r FROM free_post_preassignment p JOIN released_operating_room_slot s ON s.id=p.occurrence_id JOIN user u ON u.id=p.instrumentist_id ORDER BY 1, p.id")).map((r) => `${r.d} ${r.f} ${r.s}${r.r ? ` ${r.r}` : ""}`);
const state = async (app: App) => (await slots(app)).map((s) => `${s.d} ${s.status}${s.claimer ? ` ${s.claimer}` : ""}`);
const mission = async (app: App) => (await missions(app)).map(line);
const night = (app: App) => app.console("app:free-posts:materialize");
const MINE = "/app/i/preassignments";
const mine = (p: Page, d: string) => p.getByTestId(`preassignment-${d}`);
const occ = (p: Page, d: string) => p.getByTestId(`free-post-occurrence-${d}`);
async function posts(p: Page) { await p.goto("/app/m/planning/v2?tab=posts"); await p.getByRole("button", { name: /^Postes libres/ }).click(); await expect(p.getByRole("button", { name: "Proposer à une instrumentiste" })).toBeVisible(); return p; }
async function reserving(app: App, who: string, d = W1) { const s = await slotAt(app, d), p = await app.as(who); await rooms(p); await room(p, s.id).getByRole("button", { name: "Réserver cette salle" }).click(); return { p, confirm: dialog(p).getByRole("button", { name: "Confirmer la réservation" }) }; }
async function withdrawing(app: App, who: string, d = W1, options = {}) { const p = await app.as(who, MINE, options); await mine(p, d).getByRole("button", { name: "Me désister" }).click(); return { p, confirm: dialog(p).getByRole("button", { name: "Me désister" }) }; }
const reserve = async (app: App, who: string, d: string) => { await ok(app, who, "POST", `/api/available-rooms/${(await slotAt(app, d)).id}/take-over`, { firmCommitmentAcknowledged: true }); await app.worker(); };

// ── Proposition et réponse ───────────────────────────────────────────────────
scenario({ id: "O-01", role: `${M}, ${I}`, expected: "Manon propose les trois dates à Ines. Elle en accepte deux et refuse la troisième : deux lignes en pointillé dans son planning de mars, aucune mission, et la date refusée peut être proposée à quelqu'un d'autre.", tags: ["mobile", "cross"] }, "Proposer des dates, accepter une partie", async (app) => {
  await post(app); const m = await posts(await app.as("Manon"));
  await step("Proposer", async () => {
    await m.getByRole("button", { name: "Proposer à une instrumentiste" }).click(); const d = dialog(m); await d.getByRole("radio", { name: /Ines.*3\/3 dates/ }).check(); await expect(d.getByRole("checkbox")).toHaveCount(3);
    await d.getByRole("button", { name: "Proposer 3 dates" }).dblclick(); await toast(m, /3 date\(s\) proposée\(s\)/); await expect(occ(m, W1)).toContainText(/Ines.*réponse attendue avant le/); expect(await pre(app)).toEqual(ALL.map((x) => `${x} Ines PENDING`));
  });
  await app.worker(); expect(await notifs(app, "PREASSIGNMENT_OFFERED")).toEqual(["Ines"]); expect(await mailsTo(app, "Ines")).toHaveLength(1);
  const i = await app.as("Ines", "/app/i/offers");
  await step("Accepter deux dates, refuser la troisième", async () => {
    await expect(i.getByTestId("preassignment-offer")).toContainText(/Alpha.*Mercredi salle 4.*sans chirurgien désigné/); await i.getByRole("checkbox", { name: /17 mars/ }).uncheck(); await i.getByRole("button", { name: "Accepter (2)" }).dblclick(); await toast(i, "2 dates acceptées.");
    await i.getByRole("button", { name: "Tout refuser" }).click(); await toast(i, "1 date refusée."); await expect(i.getByTestId("preassignment-offer")).toHaveCount(0); expect(await pre(app)).toEqual([`${W1} Ines ACCEPTED`, `${W2} Ines ACCEPTED`, `${W3} Ines REFUSED`]);
  });
  await step("Planning : pointillé, jamais une mission", async () => { await i.goto("/app/i/planning?view=month&date=2027-03-01"); await expect(mine(i, W1)).toContainText("Préaffectation acceptée · En attente d'un chirurgien"); await expect(mine(i, W2)).toBeVisible(); await expect(mine(i, W3)).toHaveCount(0); expect(await missions(app)).toEqual([]); expect(await state(app)).toEqual(ALL.map((x) => `${x} AVAILABLE`)); });
  await app.worker(); expect(await notifs(app, "PREASSIGNMENT_MANAGER")).toContain("Manon"); await m.reload(); await posts(m); await expect(occ(m, W1)).toContainText(/Ines.*préaffectation acceptée, libération le/); await expect(occ(m, W3)).toContainText(/Ines.*a refusé cette date/);
});
scenario({ id: "O-02", role: M, expected: "Ines est en congé le 10 mars : la date est grisée avec le motif, les deux autres sont proposées. Ivan, sans affiliation, est grisé avec ce motif." }, "Dates et personnes écartées avec leur motif", async (app) => {
  await ok(app, "Manon", "POST", "/api/absences", { userId: seed.users.Ines, dateStart: W2, dateEnd: W2 }); await post(app); const m = await posts(await app.as("Manon")); await m.getByRole("button", { name: "Proposer à une instrumentiste" }).click(); const d = dialog(m);
  await d.getByRole("radio", { name: /Ines.*2\/3 dates/ }).check(); await expect(d.getByRole("checkbox", { name: /10 mars.*:/ })).toBeDisabled(); await expect(d.getByRole("radio", { name: /Ivan.*indisponible : .*affili/i })).toBeDisabled();
  await d.getByRole("button", { name: "Proposer 2 dates" }).click(); await toast(m, /2 date\(s\) proposée\(s\)/); expect(await pre(app)).toEqual([`${W1} Ines PENDING`, `${W3} Ines PENDING`]);
});
scenario({ id: "O-03", role: I, expected: "Réseau coupé pendant l'acceptation : message clair, rien n'est enregistré ; un nouvel essai accepte les dates une seule fois. Une erreur du serveur est signalée de la même façon.", tags: ["mobile"] }, "Accepter avec une coupure réseau", async (app) => {
  app.allowed.push(/500 POST .*accept/, /Failed to fetch|Network|Load failed/); await offered(app); const i = await app.as("Ines", MINE); const url = "**/api/me/free-post-preassignments/accept";
  await i.route(url, (r) => r.abort()); await i.getByRole("button", { name: "Tout accepter" }).click(); await expect(i.getByRole("button", { name: "Tout accepter" })).toBeEnabled(); expect(await pre(app)).toEqual(ALL.map((x) => `${x} Ines PENDING`));
  await i.unroute(url); await i.route(url, (r) => r.fulfill({ status: 500, contentType: "application/json", body: "{}" })); await i.getByRole("button", { name: "Tout accepter" }).click(); await expect(i.getByTestId("preassignment-offer")).toBeVisible();
  await i.unroute(url); await i.getByRole("button", { name: "Tout accepter" }).click(); await toast(i, "3 dates acceptées."); expect(await pre(app)).toEqual(ALL.map((x) => `${x} Ines ACCEPTED`));
});

// ── Réservation et désistement ───────────────────────────────────────────────
scenario({ id: "O-04", role: `${S}, ${I}`, expected: "Bruno réserve : la mission est à Ines sans passer par le pool. Ines se désiste avant J-14 : la réservation de Bruno reste, la mission redevient à pourvoir, Iris peut la prendre, Bruno et Manon sont prévenus.", tags: ["mobile", "cross"] }, "Réservation, puis désistement de l'instrumentiste", async (app) => {
  await offered(app, { accept: true }); const r = await reserving(app, "Bruno"); await r.confirm.click(); await toast(r.p, /Salle réservée/); expect(await mission(app)).toEqual([`${W1} 08:00-13:00 Alpha Bruno Ines ASSIGNED`]); await app.worker(); expect(await notifs(app, "OPEN_MISSION_AVAILABLE")).toEqual([]);
  const w = await withdrawing(app, "Ines"); await expect(dialog(w.p)).toContainText("sa réservation est conservée"); await w.confirm.dblclick(); await toast(w.p, /Désistement enregistré/); await expect(mine(w.p, W1)).toHaveCount(0);
  expect(await mission(app)).toEqual([`${W1} 08:00-13:00 Alpha Bruno à pourvoir OPEN`]); expect((await state(app))[0]).toBe(`${W1} CLAIMED Bruno`); await app.worker(); expect(await notifs(app, "OPEN_MISSION_AVAILABLE")).toEqual(["Iris"]); expect(await notifs(app, "PREASSIGNMENT_MANAGER")).toContain("Manon"); expect((await notifs(app)).filter((x) => x.startsWith("Bruno"))).not.toEqual([]);
  await rooms(r.p); await expect(r.p.getByTestId(`released-room-mine-${(await slotAt(app, W1)).id}`)).toBeVisible();
  const i = await app.as("Iris", "/app/i/offers"); await i.getByRole("button", { name: "Prendre la mission" }).click(); await expect(i.getByText("Ajoutée à votre planning")).toBeVisible(); expect(await mission(app)).toEqual([`${W1} 08:00-13:00 Alpha Bruno Iris ASSIGNED`]);
});
scenario({ id: "O-05", role: I, expected: "À moins de 14 jours, le bouton « Me désister » n'existe plus et l'appel direct est refusé ; Manon peut libérer Ines et la date reste proposée." }, "Désistement fermé après J-14", async (app) => {
  app.allowed.push(/409 POST .*withdraw/); const p = await soon(app, 10, { releaseLeadDays: 2 }); const { ids } = await offered(app, { post: p, dates: [day(10)], accept: true }); const i = await app.as("Ines", MINE); await expect(mine(i, day(10))).toBeVisible(); await expect(i.getByRole("button", { name: "Me désister" })).toHaveCount(0); expect((await app.api("Ines", "POST", `/api/me/free-post-preassignments/${ids[0]}/withdraw`)).status).toBe(409);
  const m = await posts(await app.as("Manon")); await occ(m, day(10)).getByRole("button", { name: "Libérer l'instrumentiste" }).click(); await dialog(m).getByRole("button", { name: "Confirmer" }).dblclick(); await toast(m, /Instrumentiste libérée/); expect(await pre(app)).toEqual([`${day(10)} Ines ENDED MANAGER_RELEASED`]); expect(await state(app)).toEqual([`${day(10)} AVAILABLE`]);
  await app.worker(); expect(await notifs(app, "PREASSIGNMENT_UPDATED")).toEqual(["Ines"]);
});
scenario({ id: "O-06", role: M, expected: "Un poste à 7 jours reste réservable, sans préaffectation possible. Manon ramène le délai à 3 jours : la date devient proposable." }, "Poste à moins de 14 jours", async (app) => {
  await soon(app, 7); const s = await slotAt(app, day(7)); await expect(await rooms(await app.as("Bruno"))).toHaveCount(1); const m = await posts(await app.as("Manon")); await m.getByRole("button", { name: "Proposer à une instrumentiste" }).click(); await expect(dialog(m)).toContainText("Aucune date n'est à proposer"); await dialog(m).getByText(/1 date non proposable/).click(); await expect(dialog(m).getByRole("listitem")).toBeVisible(); await dialog(m).getByRole("button", { name: "Annuler" }).click();
  await m.getByRole("button", { name: "Modifier", exact: true }).click(); await dialog(m).getByLabel("Jours avant la date").fill("3"); await dialog(m).getByRole("button", { name: "Enregistrer" }).click(); await expect(m.getByText(/libérée 3 jours avant/)).toBeVisible(); expect(Number(await app.one("SELECT release_lead_days FROM free_schedule_post"))).toBe(3);
  await m.getByRole("button", { name: "Proposer à une instrumentiste" }).click(); await dialog(m).getByRole("radio", { name: /Ines.*1\/1 date/ }).check(); await dialog(m).getByRole("button", { name: "Proposer 1 date" }).click(); await toast(m, /1 date\(s\) proposée/); expect(await pre(app)).toEqual([`${day(7)} Ines PENDING`]); expect((await slotAt(app, day(7))).id).toBe(s.id);
});

// ── Actions simultanées ──────────────────────────────────────────────────────
scenario({ id: "O-07", role: `${S}, ${I}`, expected: "Bruno confirme sa réservation pendant qu'Ines confirme son désistement. Quel que soit l'ordre : réservation conservée, une seule mission, à pourvoir, et Ines libre.", tags: ["cross"] }, "Réservation et désistement au même moment", async (app) => {
  await offered(app, { accept: true }); for (const d of [W1, W2]) { const r = await reserving(app, "Bruno", d), w = await withdrawing(app, "Ines", d); await Promise.all([r.confirm.click(), w.confirm.click()]); await toast(r.p, /Salle réservée/); await toast(w.p, /Désistement enregistré/); }
  expect(await mission(app)).toEqual([W1, W2].map((d) => `${d} 08:00-13:00 Alpha Bruno à pourvoir OPEN`)); expect(await state(app)).toEqual([`${W1} CLAIMED Bruno`, `${W2} CLAIMED Bruno`, `${W3} AVAILABLE`]); await app.worker(); expect(await mission(app)).toHaveLength(2);
});
scenario({ id: "O-08", role: `${S}, ${I}`, expected: "Ines accepte pendant que Bruno réserve. Si elle a répondu avant, la mission est à elle ; sinon la date lui est signalée comme prise et la mission est à pourvoir. Jamais deux missions." }, "Réservation et acceptation au même moment", async (app) => {
  app.allowed.push(/409/); await offered(app, { dates: [W1] }); const r = await reserving(app, "Bruno"), i = await app.as("Ines", MINE); await expect(i.getByTestId("preassignment-offer")).toBeVisible(); await Promise.all([r.confirm.click(), i.getByRole("button", { name: "Tout accepter" }).click()]); await toast(r.p, /Salle réservée/); await expect(i.getByTestId("preassignment-offer")).toHaveCount(0);
  const won = (await pre(app))[0] === `${W1} Ines CONVERTED`; if (!won) expect(await pre(app)).toEqual([`${W1} Ines ENDED RESERVED_BEFORE_ANSWER`]); expect(await mission(app)).toEqual([`${W1} 08:00-13:00 Alpha Bruno ${won ? "Ines ASSIGNED" : "à pourvoir OPEN"}`]);
});
scenario({ id: "O-09", role: `Système, ${S}`, expected: "La libération automatique tourne pendant que Bruno réserve la date échue : la réservation aboutit, la mission est à pourvoir, Ines est libérée et prévenue une seule fois." }, "Libération automatique et réservation au même moment", async (app) => {
  await offered(app, { accept: true }); await app.sql("UPDATE free_post_preassignment p JOIN released_operating_room_slot s ON s.id=p.occurrence_id SET p.release_on=? WHERE s.occurrence_date=?", [day(0), W1]); const r = await reserving(app, "Bruno"); await Promise.all([r.confirm.click(), night(app)]); await toast(r.p, /Salle réservée/); await app.worker();
  expect(await pre(app)).toEqual([`${W1} Ines ENDED RELEASE_DEADLINE`, `${W2} Ines ACCEPTED`, `${W3} Ines ACCEPTED`]); expect(await mission(app)).toEqual([`${W1} 08:00-13:00 Alpha Bruno à pourvoir OPEN`]); expect(Number(await app.one("SELECT COUNT(*) FROM notification_event n JOIN user u ON u.id=n.user_id WHERE u.firstname='Ines' AND n.channel='IN_APP' AND n.event_type='PREASSIGNMENT_UPDATED'"))).toBe(1);
});
scenario({ id: "O-10", role: `Système, ${I}`, expected: "Désistement, réservation et libération automatique lancés ensemble : réservation conservée, une seule mission à pourvoir, une seule fin de préaffectation." }, "Trois actions au même moment", async (app) => {
  app.allowed.push(/409 POST .*withdraw/); await offered(app, { dates: [W1], accept: true }); await app.sql("UPDATE free_post_preassignment SET release_on=?", [day(1)]); const r = await reserving(app, "Bruno"), w = await withdrawing(app, "Ines"); await app.sql("UPDATE free_post_preassignment SET release_on=?", [day(0)]); await Promise.all([r.confirm.click(), w.confirm.click(), night(app)]); await toast(r.p, /Salle réservée/); await expect(dialog(w.p)).toHaveCount(0);
  expect(await mission(app)).toEqual([`${W1} 08:00-13:00 Alpha Bruno à pourvoir OPEN`]); expect(await state(app)).toContain(`${W1} CLAIMED Bruno`); expect(await pre(app)).toHaveLength(1); expect((await pre(app))[0]).toMatch(/Ines ENDED/);
});

// ── Échéances ────────────────────────────────────────────────────────────────
scenario({ id: "O-11", role: "Système", expected: "À la date de libération sans réservation : Ines est libérée et prévenue, la date reste visible et réservable, et la mission créée ensuite est à pourvoir. Une seconde exécution ne change rien." }, "Libération automatique sans réservation", async (app) => {
  await offered(app, { dates: [W1], accept: true }); await app.sql("UPDATE free_post_preassignment SET release_on=?", [day(0)]); await night(app); await night(app); await app.worker(); expect(await pre(app)).toEqual([`${W1} Ines ENDED RELEASE_DEADLINE`]); expect(await state(app)).toContain(`${W1} AVAILABLE`);
  const i = await app.as("Ines", MINE); await expect(i.getByText("Aucune préaffectation en cours")).toBeVisible(); await i.goto("/app/i/notifications"); await expect(i.getByText(/3 mars|03\/03/).first()).toBeVisible(); expect(await mailsTo(app, "Ines")).toHaveLength(2);
  const r = await reserving(app, "Bruno"); await r.confirm.click(); await toast(r.p, /Salle réservée/); expect(await mission(app)).toEqual([`${W1} 08:00-13:00 Alpha Bruno à pourvoir OPEN`]);
});
scenario({ id: "O-12", role: "Système", expected: "Sans réponse après le délai, la proposition disparaît chez Ines sans supprimer le poste ; une page restée ouverte reçoit l'explication, et Manon peut proposer la date à Iris." }, "Délai de réponse dépassé", async (app) => {
  const { post: p } = await offered(app, { dates: [W1] }); const i = await app.as("Ines", MINE); await expect(i.getByTestId("preassignment-offer")).toBeVisible(); await app.sql("UPDATE free_post_preassignment SET respond_by='2026-12-30 10:00:00'"); await i.getByRole("button", { name: "Tout accepter" }).click(); await expect(i.getByText(/3 mars.*délai de réponse est dépassé/)).toBeVisible();
  await night(app); await app.worker(); expect(await pre(app)).toEqual([`${W1} Ines ENDED RESPONSE_DEADLINE`]); expect(await state(app)).toEqual(ALL.map((x) => `${x} AVAILABLE`)); await offered(app, { post: p, who: "Iris", dates: [W1] }); expect(await pre(app)).toEqual([`${W1} Ines ENDED RESPONSE_DEADLINE`, `${W1} Iris PENDING`]);
});

// ── Règles voisines ──────────────────────────────────────────────────────────
scenario({ id: "O-13", role: I, expected: "Ines, préaffectée dans 30 jours le matin, ne peut pas prendre une mission au même moment : l'offre dit pourquoi et l'appel direct est refusé ; Iris le peut. Puis Ines pose un congé ce jour-là : sa préaffectation prend fin, Manon est prévenue, la date reste proposée." }, "Engagement réel et absence", async (app) => {
  app.allowed.push(/409 POST .*claim/); const d = day(30), p = await soon(app, 30); await offered(app, { post: p, dates: [d], accept: true }); const id = await openMission(app, { day: 30, mode: "POOL" }); const i = await app.as("Ines", "/app/i/offers"); await expect(i.getByTestId("offer-claim-block")).toContainText(/Vous ne pouvez pas prendre cette mission/); expect((await app.api("Ines", "POST", `/api/missions/${id}/claim`)).status).toBe(409);
  const r = await app.as("Iris", "/app/i/offers"); await r.getByRole("button", { name: "Prendre la mission" }).click(); await expect(r.getByText("Ajoutée à votre planning")).toBeVisible(); expect(await app.one("SELECT u.firstname FROM mission m JOIN user u ON u.id=m.instrumentist_id WHERE m.id=?", [id])).toBe("Iris");
  await i.goto("/app/i/absences"); await (await selfAbsence(i, d)).getByRole("button", { name: "Créer l'absence" }).click(); await expect.poll(async () => (await pre(app))[0]).toBe(`${d} Ines ENDED ABSENCE`); await app.worker(); expect(await state(app)).toEqual([`${d} AVAILABLE`]); expect(await notifs(app, "PREASSIGNMENT_MANAGER")).toContain("Manon");
});
scenario({ id: "O-14", role: "Tous", expected: "Un chirurgien et une autre instrumentiste ne peuvent ni lire, ni répondre, ni libérer à la place d'Ines. Iris ne voit rien de la proposition." }, "Permissions sur les préaffectations", async (app) => {
  app.allowed.push(/40[34]/); const { post: p, ids } = await offered(app, { dates: [W1] }); const s = await slotAt(app, W1); const no = async (who: string, method: string, url: string, body?: unknown) => expect([403, 404], `${who} ${method} ${url}`).toContain((await app.api(who, method, url, body)).status);
  for (const who of ["Iris", "Bruno"]) { await no(who, "POST", "/api/me/free-post-preassignments/accept", { ids }); await no(who, "POST", `/api/me/free-post-preassignments/${ids[0]}/withdraw`); await no(who, "POST", `/api/planning/free-post-preassignments/${ids[0]}/release`); await no(who, "GET", `/api/planning/free-posts/${p.id}/preassignment-candidates`); await no(who, "POST", `/api/planning/free-posts/${p.id}/preassignment-offers`, { instrumentistId: seed.users.Iris, occurrenceIds: [s.id] }); }
  await no("Manon", "POST", "/api/me/free-post-preassignments/accept", { ids }); const i = await app.as("Iris", "/app/i/offers"); await expect(i.getByText("Aucune offre disponible")).toBeVisible(); await expect(i.getByTestId("preassignment-offer")).toHaveCount(0); expect(await pre(app)).toEqual([`${W1} Ines PENDING`]);
});

// ── Annonce des nouveaux postes libres ───────────────────────────────────────
scenario({ id: "O-15", role: `${M}, ${S}`, expected: "Un nouveau poste à Alpha est annoncé une seule fois à Anne et Bruno, pas aux chirurgiens des autres sites. Le réglage du site coupé, le poste suivant n'est pas annoncé." }, "Annoncer un nouveau poste libre", async (app) => {
  await post(app); await app.worker(); expect(await notifs(app, "FREE_POST_PUBLISHED")).toEqual(["Anne", "Bruno"]); const count = () => app.one("SELECT COUNT(*) FROM notification_event WHERE event_type='FREE_POST_PUBLISHED'"); const n = Number(await count());
  const b = await app.as("Bruno", "/app/s/notifications"); await expect(b.getByText(new RegExp(T)).first()).toBeVisible(); const m = await app.as("Manon", "/app/m/planning/v2?tab=settings"); await m.getByText("Communication des absences", { exact: true }).first().click(); const toggle = m.getByRole("switch", { name: "Annoncer les nouveaux postes libres du site Alpha" }); await toggle.click(); await toast(m, "Réglage enregistré");
  await post(app, { title: "Autre salle" }); await app.worker(); expect(Number(await count())).toBe(n); expect(await app.sql("SELECT c.announce_free_posts a, c.notify_colleagues_enabled n FROM absence_communication_site_config c JOIN hospital h ON h.id=c.site_id WHERE h.name='Alpha'")).toEqual([expect.objectContaining({ a: 0 })]);
});
