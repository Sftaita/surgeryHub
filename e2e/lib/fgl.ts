// Gestes communs aux modules F (absences), G (postes libres) et L 1re moitié.
import { choose, expect, seed, type App } from "./recette";
import type { Locator, Page } from "@playwright/test";

export const MON = "2027-03-01", TUE = "2027-03-02", THU = "2027-03-04", MON2 = "2027-03-08";
export const ROOMS = "/app/s/planning/salles-disponibles", MROOMS = "/app/m/planning/v2?tab=rooms", ALERTS = "/app/m/planning/v2?tab=alerts", ABS = "/app/m/planning/absences";
/** Date telle qu'affichée par le navigateur (fr-BE), avec ou sans zéro. */
export const be = (d: string) => d.split("-").reverse().join("/");
/** Le message est affiché à l'écran (pastille « toast »). */
export const toast = (p: Page, t: string | RegExp) => expect(p.getByRole("status", { includeHidden: true }).filter({ hasText: t }).first()).toBeVisible({ timeout: 15_000 });
export const dialog = (p: Page) => p.getByRole("dialog").last();

// ── Préparation (API) ────────────────────────────────────────────────────────
export async function ok(app: App, user: string, method: string, url: string, body?: unknown) {
  const r = await app.api(user, method, url, body); expect(r.status, `${method} ${url} ${JSON.stringify(r.body)}`).toBeLessThan(300); return r.body;
}
export async function generated(app: App, adjustments: unknown[] = []) { await ok(app, "Manon", "POST", "/api/planning/v2/generate", { siteGroupId: seed.group, year: 2027, month: 3, adjustments }); return Number(await app.one("SELECT MAX(id) FROM planning_version")); }
/** Planning de mars 2027 publié ; les messages de publication sont traités et la boîte mail vidée de sens par « since ». */
export async function published(app: App, adjustments: unknown[] = []) {
  const id = await generated(app, adjustments); await ok(app, "Manon", "POST", "/api/planning/v2/deploy", { planningVersionId: id, sendPdf: false }); await app.worker(); return id;
}
export const absent = (app: App, who: string, from: string, to = from) => ok(app, "Manon", "POST", "/api/absences", { userId: seed.users[who], dateStart: from, dateEnd: to });
/** Changement de chirurgien du 1er mars (Anne → Bruno), tel que l'éditeur de construction l'envoie. */
export const replacedBy = (who: string, d = MON) => ({ lineKey: `${seed.posts.anne}_${d}`, action: "MODIFY", base: { surgeonId: seed.users.Anne }, changes: { surgeonId: seed.users[who] } });

// ── Lecture ──────────────────────────────────────────────────────────────────
export const slots = (app: App, where = "1=1") => app.sql<{ id: number; d: string; site: string; status: string; source: string; claimer: string | null; mission: number | null }>(
  `SELECT s.id, DATE(s.occurrence_date) d, h.name site, s.status, s.source, u.firstname claimer, s.takeover_mission_id mission FROM released_operating_room_slot s JOIN hospital h ON h.id=s.site_id LEFT JOIN user u ON u.id=s.claimed_by_id WHERE ${where} ORDER BY s.occurrence_date, s.id`);
export const slotAt = async (app: App, d: string) => { const s = await slots(app, `s.occurrence_date='${d}'`); expect(s, `une salle au ${d}`).toHaveLength(1); return s[0]; };
export const absences = async (app: App, who: string) => (await app.sql(`SELECT date_start a, date_end b FROM absence WHERE user_id=${seed.users[who]} ORDER BY 1`)).map((r) => `${r.a.slice(0, 10)}→${r.b.slice(0, 10)}`);
/** Notifications dans l'application : « Prénom TYPE ». */
export const notifs = async (app: App, type?: string) => (await app.sql(`SELECT DISTINCT u.firstname f, n.event_type t FROM notification_event n JOIN user u ON u.id=n.user_id WHERE n.channel='IN_APP' ${type ? `AND n.event_type='${type}'` : ""} ORDER BY 1,2`)).map((r) => (type ? r.f : `${r.f} ${r.t}`));
export const mailsTo = async (app: App, who: string) => (await app.mails()).filter((m) => m.to === who.toLowerCase());

// ── Écrans ───────────────────────────────────────────────────────────────────
export const room = (p: Page, id: number): Locator => p.getByTestId(`available-room-row-${id}`);
export const roomRow = (p: Page, id: number): Locator => p.getByRole("row").filter({ has: p.getByTestId(`room-history-${id}`) });
/** Salles proposées au chirurgien, page chargée. */
export async function rooms(p: Page) {
  await p.goto(ROOMS); await expect(p.locator('[data-testid^="available-room-row-"]').first().or(p.getByText("Aucune salle disponible pour cette sélection."))).toBeVisible({ timeout: 15_000 });
  return p.locator('[data-testid^="available-room-row-"]');
}
export async function managerRooms(p: Page) {
  await p.goto(MROOMS); await expect(p.locator('[data-testid^="room-history-"]').first().or(p.getByText("Aucune salle disponible ne correspond à ces filtres."))).toBeVisible({ timeout: 15_000 });
  return p.locator('[data-testid^="room-history-"]');
}
export async function managerAbsence(p: Page, who: string, days: { from: string; to: string } | string[], reason?: string) {
  if (!p.url().includes(ABS)) await p.goto(ABS);
  await p.getByRole("button", { name: "Nouvelle absence" }).click(); const d = dialog(p);
  await choose(d, /^Personne/, new RegExp(who));
  if (Array.isArray(days)) { await d.getByRole("button", { name: "Jours isolés" }).click(); for (const x of days) { await d.getByLabel("Ajouter une date").fill(x); await d.getByRole("button", { name: "Ajouter", exact: true }).click(); } }
  else { await d.getByLabel("Du", { exact: true }).fill(days.from); await d.getByLabel("Au", { exact: true }).fill(days.to); }
  if (reason) await d.getByLabel(/^Motif/).fill(reason);
  return d.getByRole("button", { name: "Enregistrer" });
}
export async function selfAbsence(p: Page, from: string, to = from) {
  const d = p.getByRole("dialog"); if (!(await d.count())) await p.getByRole("button", { name: "+ Ajouter" }).click();
  if (from === to) { await d.getByRole("button", { name: "Jour unique" }).click(); await d.getByLabel("Date", { exact: true }).fill(from); }
  else { await d.getByRole("button", { name: "Période" }).click(); await d.getByLabel("Du", { exact: true }).fill(from); await d.getByLabel("Au", { exact: true }).fill(to); }
  return d;
}
