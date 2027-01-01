// Publication : gestes sur le planning publié, lecture des e-mails et des PDF reçus.
import { execFileSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import type { Page } from "@playwright/test";
import { expect, choose, type App } from "./recette";
import { mailPort } from "./config.mjs";
import { Editor, editor, missions } from "./construction";

export const names = ["Anne", "Bruno", "Carla", "Denis", "Ines", "Iris", "Ilan", "Ivan"];
export function pdfText(data: Buffer): string {
  const f = path.join(os.tmpdir(), `e2e-${process.pid}-${Date.now()}.pdf`);
  fs.writeFileSync(f, data);
  try { return execFileSync("pdftotext", ["-raw", "-enc", "UTF-8", f, "-"], { encoding: "utf8" }); } finally { fs.rmSync(f); }
}
/** Lignes de mission d'un PDF de planning : « 2027-03-01 08:00-13:00 Anne Ines Alpha » (seulement ce que le document imprime). */
export function pdfLines(text: string): string[] {
  // Les cellules étroites passent à la ligne : on lit chaque mission de son heure à la suivante, espaces réduits.
  const flat = text.replace(/Généré le [\d/]+( \d\d:\d\d)?/g, "").replace(/\d\d\/\d\d\/\d{4}\s*—\s*\d\d\/\d\d\/\d{4}/g, "").replace(/\s+/g, " ");
  const out: string[] = []; let day = "", current: { at: string; text: string } | null = null;
  const flush = () => { if (current) out.push([current.at, ...names.filter((n) => current!.text.includes(`${n} Recette`)), ...["Alpha", "Beta", "Gamma"].filter((x) => new RegExp(`\\b${x}\\b`).test(current!.text))].join(" ")); current = null; };
  for (const part of flat.split(/(\d\d\/\d\d\/\d{4}|\d\d:\d\d\s*[–-]?\s*\d\d:\d\d)/)) {
    const d = part.match(/^(\d\d)\/(\d\d)\/(\d{4})$/), t = part.match(/^(\d\d:\d\d)\s*[–-]?\s*(\d\d:\d\d)$/);
    if (d) { flush(); day = `${d[3]}-${d[2]}-${d[1]}`; } else if (t) { flush(); current = { at: `${day} ${t[1]}-${t[2]}`, text: "" }; } else if (current) current.text += part;
  }
  flush(); return out.sort();
}
export type M = Awaited<ReturnType<typeof missions>>[number];
export const asGlobal = (m: M) => [m.d, `${m.s}-${m.e}`, ...names.filter((n) => n === m.surgeon || n === m.inst), m.site].join(" ");
export async function received(app: App, to: string, subject: RegExp) {
  const l = (await app.mails()).filter((m) => m.to === to && subject.test(m.subject));
  expect(l, `un seul e-mail ${subject} pour ${to}`).toHaveLength(1);
  return app.mail(l[0].id);
}
export async function publish(app: App, months = ["2027-03"], user = "Manon", target?: string): Promise<Editor> {
  const e = await editor(app, months, user, target); await e.generate(); await e.deploy(); await app.worker(); return e;
}
export async function clearMail(app: App) { await fetch(`http://127.0.0.1:${mailPort(app.i)}/api/v1/messages`, { method: "DELETE" }); await app.sql("DELETE FROM messenger_messages"); }
/** « Planning publié » chargé sur une période. */
export async function living(page: Page, from: string, to: string, site?: string) {
  await page.goto("/app/m/planning/living");
  await page.getByLabel("Du", { exact: true }).fill(from); await page.getByLabel("Au", { exact: true }).fill(to);
  if (site) await choose(page, /site/i, site);
  await page.getByRole("button", { name: "Charger le planning" }).click(); await expect(page.getByRole("table").first()).toBeVisible();
  return page.locator("tbody tr").filter({ has: page.getByRole("button", { name: "Changer d'instrumentiste" }).or(page.locator('[data-testid^="cancel-mission-"]')) });
}
/** Mode modification d'un mois publié. */
export async function modify(page: Page) {
  await page.goto("/app/m/planning/v2?tab=generate"); await new Editor(page).months(["2027-03"]);
  await choose(page, "Site ou groupe de sites", "Groupe Recette");
  await page.getByRole("button", { name: "Modifier ce mois déjà généré" }).click(); await expect(page.getByText(/Modifier le planning —/)).toBeVisible();
  await expect(page.locator('[data-testid^="line-"]').first()).toBeVisible({ timeout: 15_000 });
}
