// Gestes de l'écran « Générer planning » (éditeur de construction).
import { expect, choose, type App } from "./recette";
import type { Locator, Page } from "@playwright/test";

export const MONTHS = ["Janvier", "Février", "Mars", "Avril", "Mai", "Juin", "Juillet", "Août", "Septembre", "Octobre", "Novembre", "Décembre"];
export const fr = (iso: string) => { const [y, m] = iso.split("-"); return `${MONTHS[Number(m) - 1]} ${y}`; };

export class Editor {
  constructor(readonly page: Page) {}
  get panel(): Locator { return this.page.getByTestId("construction-inspector"); }
  button(name: string | RegExp) { return this.page.getByRole("button", { name, exact: typeof name === "string" }); }
  /** Toutes les lignes affichées (postes, ajouts, retraits). */
  get rows(): Locator { return this.page.locator('[data-testid^="line-"]').filter({ has: this.page.getByRole("checkbox") }); }
  /** Lignes d'une date (« 2027-03-01 »), éventuellement filtrées sur un texte. */
  row(date: string, text?: string | RegExp): Locator {
    // Un ajout n'a pas sa date dans sa clé : on passe par le bloc de la journée.
    const day = this.page.getByText(new RegExp(`^\\S+ · ${Number(date.slice(8))} ${MONTHS[Number(date.slice(5, 7)) - 1]}$`, "i"));
    const lines = this.page.locator('[data-testid^="line-"]').filter({ has: this.page.getByRole("checkbox") });
    const l = this.page.locator("div").filter({ has: day }).filter({ has: lines }).last().locator('[data-testid^="line-"]').filter({ has: this.page.getByRole("checkbox") });
    return (text ? l.filter({ hasText: text }) : l).first();
  }
  added(text: string | RegExp): Locator { return this.page.locator('[data-testid^="line-add:"]').filter({ hasText: text }).first(); }
  async open(months: string[], target = "Groupe Recette") {
    if (!this.page.url().includes("tab=generate")) await this.page.goto("/app/m/planning/v2?tab=generate");
    await this.months(months);
    await choose(this.page, "Site ou groupe de sites", target);
    return this;
  }
  async months(months: string[]) {
    const chips = this.page.locator(".MuiChip-root").filter({ hasText: /^(Janvier|Février|Mars|Avril|Mai|Juin|Juillet|Août|Septembre|Octobre|Novembre|Décembre) 20\d\d( · .*)?$/ });
    await expect(chips.first()).toBeVisible();
    for (const m of months.map(fr)) { const c = chips.filter({ hasText: m }); if (!(await selected(c))) await c.click(); }
    for (const x of await chips.allInnerTexts()) { const t = x.split(" · ")[0]; if (months.map(fr).includes(t)) continue; const c = chips.filter({ hasText: t }); if (await selected(c)) await c.click(); }
  }
  /** Rouvre le brouillon signalé à côté du mois. */
  async reopen() {
    if (!this.page.url().includes("tab=generate")) await this.page.goto("/app/m/planning/v2?tab=generate");
    await this.page.getByRole("button", { name: "Ouvrir le brouillon" }).first().click(); await expect(this.rows.first()).toBeVisible({ timeout: 15_000 }); await this.settled(); return this;
  }
  async preview() { await this.button("Prévisualiser").click(); await this.settled(); }
  /** Le serveur a répondu aux dernières modifications. */
  async settled() {
    await this.page.waitForTimeout(350);
    await expect(this.page.getByText(/Analyse des postes|Vérification…/)).toHaveCount(0, { timeout: 20_000 });
  }
  async select(row: Locator) { await row.click(); await expect(this.panel).toBeVisible(); }
  async set(field: "Chirurgien" | "Site" | "Instrumentiste", option: string | RegExp) { await choose(this.panel, new RegExp(`^${field}`), option); await this.settled(); }
  async time(which: 0 | 1, value: string) { await this.panel.locator('input[type="time"]').nth(which).fill(value); await this.settled(); }
  async date(value: string) { await this.panel.locator('input[type="date"]').first().fill(value); await this.settled(); }
  async remove(row: Locator) { await this.select(row); await this.button("Retirer du planning").click(); await this.settled(); }
  async generate() { await this.button(/^Générer (les missions|avec modifications)$/).click(); await expect(this.button(/Déployer le planning|Enregistrer les modifications/)).toBeVisible({ timeout: 30_000 }); await this.settled(); }
  async save() { await this.button("Enregistrer les modifications").click(); await expect(this.button("Déployer le planning")).toBeEnabled({ timeout: 20_000 }); await this.settled(); }
  async deploy() { await this.button("Déployer le planning").click(); await expect(this.page.getByText(/Planning déployé — \d+ mission/).first()).toBeVisible({ timeout: 30_000 }); }
}
export const editor = async (app: App, months = ["2027-03"], user = "Manon", target?: string) => { const e = new Editor(await app.as(user)); await e.open(months, target); await e.preview(); return e; };
async function selected(chip: Locator) { return (await chip.getAttribute("class"))?.includes("filled") && !!(await chip.locator("svg").count()); }
/** Missions en base, telles qu'un manager les lirait. */
export const missions = (app: App, where = "1=1") => app.sql<{ d: string; s: string; e: string; site: string; surgeon: string; inst: string | null; status: string; type: string }>(
  `SELECT DATE(m.start_at) d, TIME_FORMAT(m.start_at,'%H:%i') s, TIME_FORMAT(m.end_at,'%H:%i') e, h.name site, su.firstname surgeon, i.firstname inst, m.status, m.type
   FROM mission m JOIN hospital h ON h.id=m.site_id JOIN user su ON su.id=m.surgeon_id LEFT JOIN user i ON i.id=m.instrumentist_id WHERE ${where} ORDER BY m.start_at, h.name, su.firstname, m.id`);
export const line = (m: Awaited<ReturnType<typeof missions>>[number]) => `${m.d} ${m.s}-${m.e} ${m.site} ${m.surgeon} ${m.inst ?? "à pourvoir"} ${m.status}`;
