// Préparation des données et gestes communs aux modules K, L (2e moitié), J (facturation) et M.
import fs from "node:fs";
import { expect, seed, type App } from "./recette";
import type { Download, Locator, Page } from "@playwright/test";

/** Date AAAA-MM-JJ à n jours d'aujourd'hui (heure de Bruxelles). */
export const day = (n: number) => { const [y, m, d] = new Date().toLocaleDateString("sv-SE", { timeZone: "Europe/Brussels" }).split("-").map(Number); return new Date(Date.UTC(y, m - 1, d + n)).toISOString().slice(0, 10); };
export const frDate = (iso: string) => iso.split("-").reverse().join("/");
const zoned = (d: string, t: string) => { const o = new Date(`${d}T12:00:00Z`).toLocaleString("en-US", { timeZone: "Europe/Brussels", timeZoneName: "longOffset" }).match(/GMT([+-]\d\d:\d\d)/)![1]; return `${d}T${t}:00${o}`; };
export type Mk = { site?: string; surgeon?: string; inst?: string; day?: number; from?: string; to?: string; type?: "BLOCK" | "CONSULTATION"; mode?: "POOL" | "DIRECT" | "TARGETED" };
let slot = 0;
const must = (r: { status: number; body: any }, what: string) => { if (r.status >= 300) throw new Error(`Préparation « ${what} » : ${r.status} ${JSON.stringify(r.body).slice(0, 400)}`); return r.body; };

/** Mission créée par l'API du manager puis placée à la date voulue (passée comprise). */
export async function mission(app: App, o: Mk = {}): Promise<number> {
  const mode = o.mode ?? (o.inst ? "DIRECT" : undefined), tmp = day(200 + slot++ % 100), from = o.from ?? "08:00", to = o.to ?? "13:00", d = day(o.day ?? 10);
  const m = must(await app.api("Manon", "POST", "/api/missions", { siteId: seed.sites[o.site ?? "Alpha"], type: o.type ?? "BLOCK", schedulePrecision: "EXACT", startAt: zoned(tmp, from), endAt: zoned(tmp, to), surgeonUserId: seed.users[o.surgeon ?? "Anne"], dispatchMode: mode, dispatchInstrumentistId: o.inst ? seed.users[o.inst] : undefined }), "mission");
  await app.sql("UPDATE mission SET start_at=?, end_at=? WHERE id=?", [`${d} ${from}:00`, `${d} ${to}:00`, m.id]);
  return m.id;
}
export const status = (app: App, id: number) => app.one<string>("SELECT status FROM mission WHERE id=?", [id]);
export const interventionType = (app: App, code = "PTG") => app.one<number>("SELECT id FROM intervention_type WHERE code=?", [code]);
export const item = (app: App) => app.one<number>("SELECT id FROM material_item WHERE reference_code='REC-001'");

/** Encodage complet par l'API de l'instrumentiste : PTG, n vis, heures. */
export async function encode(app: App, id: number, inst = "Ines", qty = 2, from = "08:00", to = "12:00") {
  const d = String(await app.one("SELECT DATE(start_at) FROM mission WHERE id=?", [id])).slice(0, 10);
  const i = must(await app.api(inst, "POST", `/api/missions/${id}/interventions`, { interventionTypeId: await interventionType(app), primaryFirmId: seed.firm, orderIndex: 0 }), "intervention");
  if (qty) must(await app.api(inst, "POST", `/api/missions/${id}/material-lines`, { itemId: await item(app), missionInterventionId: i.id, quantity: qty }), "matériel");
  must(await app.api(inst, "PATCH", `/api/missions/${id}/execution`, { actualStartAt: zoned(d, from), actualEndAt: zoned(d, to) }), "heures");
  return i.id as number;
}
export async function submit(app: App, id: number, inst = "Ines") { must(await app.api(inst, "POST", `/api/missions/${id}/submit`, { noMaterial: false }), "soumission"); }
export async function validate(app: App, id: number) { must(await app.api("Manon", "POST", `/api/missions/${id}/encoding/validate`, {}), "validation"); }
/** Forfait PTG 300 €, vis 25 €, Ines 50 €/h : tarifs valables depuis deux ans. */
export async function tariffs(app: App) {
  const from = day(-700), b = `/api/firms/${seed.firm}/pricing-rules`;
  must(await app.api("Manon", "POST", b, { ruleType: "INTERVENTION_FEE", unitPrice: "300.00", interventionTypeId: await interventionType(app), validFrom: from }), "forfait");
  must(await app.api("Manon", "POST", b, { ruleType: "MATERIAL_FEE", unitPrice: "25.00", materialItemId: await item(app), validFrom: from }), "tarif matériel");
  for (const n of ["Ines", "Iris"]) { must(await app.api("Manon", "POST", `/api/instrumentists/${seed.users[n]}/rates`, { rateType: "HOURLY_RATE", amount: "50.00", validFrom: from }), "taux"); must(await app.api("Manon", "POST", `/api/instrumentists/${seed.users[n]}/rates`, { rateType: "CONSULTATION_FEE", amount: "40.00", validFrom: from }), "forfait consultation"); }
}
/** Calcul financier approuvé (350 € firme : 300 + 2 × 25 ; 200 € instrumentiste : 4 h × 50). */
export async function approved(app: App, id: number) {
  const list = must(await app.api("Manon", "GET", `/api/missions/${id}/financial-calculations`), "calculs");
  const c = list.at(-1) ?? must(await app.api("Manon", "POST", `/api/missions/${id}/financial-calculations`, {}), "calcul");
  if (c.status !== "APPROVED") must(await app.api("Manon", "POST", `/api/financial-calculations/${c.id}/approve`, {}), "approbation");
  return c.id as number;
}
/** Mission passée, encodée, validée et valorisée. */
export async function billable(app: App, o: Mk = {}) { const id = await mission(app, { inst: "Ines", day: -3, ...o }); await encode(app, id, o.inst ?? "Ines"); await submit(app, id, o.inst ?? "Ines"); await validate(app, id); await approved(app, id); return id; }

/** Débordement horizontal : la page défile de côté, ou un bouton / champ / lien est coupé au bord de l'écran sans zone défilante pour l'atteindre. */
export async function overflow(page: Page) {
  return page.evaluate(() => {
    const w = document.documentElement.clientWidth, extra = Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - w, name = (e: Element) => `${e.tagName.toLowerCase()} « ${((e as HTMLElement).innerText || e.getAttribute("aria-label") || "").slice(0, 30).replace(/\n/g, " ")} »`;
    if (extra > 1) return `${extra}px : ${[...document.querySelectorAll("body *")].filter((e) => e.getBoundingClientRect().right > w + 1).slice(0, 4).map(name).join(" ; ")}`;
    const cut = [...document.querySelectorAll<HTMLElement>("button, a, input, [role=button], [role=tab]")].filter((e) => {
      const r = e.getBoundingClientRect(); if (!r.width || !r.height || r.right <= w + 2 || r.left >= w || getComputedStyle(e).visibility === "hidden") return false;
      for (let a = e.parentElement; a; a = a.parentElement) { const o = getComputedStyle(a).overflowX; if ((o === "auto" || o === "scroll") && a.scrollWidth > a.clientWidth) return false; }
      return true;
    });
    return cut.length ? `coupé au bord : ${cut.slice(0, 4).map(name).join(" ; ")}` : null;
  });
}
/** La page a fini de charger : plus d'indicateur, plus de requête. */
export async function ready(page: Page) { await page.waitForLoadState("networkidle").catch(() => {}); await expect(page.locator(".MuiCircularProgress-root:visible, .MuiLinearProgress-indeterminate:visible, .MuiSkeleton-root:visible")).toHaveCount(0, { timeout: 20_000 }); }
export async function saved(d: Download) { const p = await d.path(); return { name: d.suggestedFilename(), data: fs.readFileSync(p) }; }
/** Affiche le mois de cette date (les écrans s'ouvrent sur le mois en cours, qui peut venir de changer). */
export async function month(page: Page, iso: string) { await ready(page); if (iso.slice(0, 7) !== day(0).slice(0, 7)) { await page.getByRole("button", { name: "Mois précédent" }).click(); await ready(page); } }
/** Ramène une mission valorisée à aujourd'hui (écrans limités au mois en cours). */
export async function toToday(app: App, id: number) {
  await app.sql("UPDATE mission SET end_at=TIMESTAMP(?,TIME(end_at)), start_at=TIMESTAMP(?,TIME(start_at)) WHERE id=?", [day(0), day(0), id]);
  await app.sql("UPDATE mission_execution SET actual_start_at=TIMESTAMP(?,TIME(actual_start_at)), actual_end_at=TIMESTAMP(?,TIME(actual_end_at)) WHERE mission_id=?", [day(0), day(0), id]);
  await app.sql("UPDATE financial_calculation c JOIN financial_calculation_line l ON l.financial_calculation_id=c.id SET c.effective_at=TIMESTAMP(?,TIME(c.effective_at)), l.effective_at=TIMESTAMP(?,TIME(l.effective_at)) WHERE c.mission_id=?", [day(0), day(0), id]);
}
/** Va à l'adresse une fois l'accueil affiché (Firefox abandonne une navigation lancée pendant une redirection). */
export async function go(page: Page, url: string) { await ready(page); await expect(async () => { await page.goto(url); }).toPass({ timeout: 20_000 }); return page; }
export const mainOf = (page: Page): Locator => page.locator("main");
