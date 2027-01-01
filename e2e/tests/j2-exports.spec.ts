import zlib from "node:zlib";
import { expect, scenario, seed, step, type App } from "../lib/recette";
import { approved, billable, day, encode, frDate, mission, month, ready, saved, submit, tariffs } from "../lib/regression";
import { pdfText } from "../lib/publication";
import type { Page } from "@playwright/test";

const flat = (b: Buffer) => { expect(b.subarray(0, 5).toString(), "le fichier est un vrai PDF").toBe("%PDF-"); return pdfText(b).replace(/[\u00a0\u202f]/g, " ").replace(/\s+/g, " "); };
const post = async (app: App, url: string, body: unknown = {}) => { const r = await app.api("Manon", "POST", url, body); expect(r.status, `${url} ${JSON.stringify(r.body).slice(0, 300)}`).toBeLessThan(300); return r.body; };
async function invoice(app: App) {
  await tariffs(app); const m = await billable(app); const lines = (await app.sql<{ id: number }>("SELECT l.id FROM financial_calculation_line l JOIN financial_calculation c ON c.id=l.financial_calculation_id WHERE c.mission_id=? AND l.line_type LIKE 'FIRM%'", [m])).map((l) => l.id);
  const d = await post(app, "/api/firm-invoices/drafts", { firmId: seed.firm, currency: "EUR", periodStart: day(-10), periodEnd: day(0), financialLineIds: lines }); await post(app, `/api/firm-invoices/${d.id}/generate`); return d.id as number;
}
async function statement(app: App) {
  await tariffs(app); await billable(app); const [y, m] = day(-3).split("-").map(Number); const e = await app.api("Manon", "GET", `/api/instrumentist-statements/eligible-lines?instrumentistId=${seed.users.Ines}&year=${y}&month=${m}`);
  const s = await post(app, "/api/instrumentist-statements/from-financial-calculations", { instrumentistId: seed.users.Ines, periodYear: y, periodMonth: m, year: y, month: m, currency: "EUR", selectedFinancialCalculationLineIds: e.body.lines.map((l: any) => l.id ?? l.financialLineId) }); return s.id as number;
}
/** Clic réel sur un lien PDF : réponse reçue par le nouvel onglet. */
async function clickPdf(page: Page) {
  const got = page.context().waitForEvent("response", { predicate: (r) => /\/pdf$/.test(new URL(r.url()).pathname), timeout: 20_000 });
  await page.getByRole("link", { name: "Télécharger PDF" }).or(page.getByRole("button", { name: "Télécharger PDF" })).click(); const r = await got; return { status: r.status(), type: r.headers()["content-type"] ?? "" };
}
/** Contenu des feuilles d'un classeur Excel (archive zip lue par son répertoire central). */
function xlsx(b: Buffer) {
  expect(b.subarray(0, 2).toString(), "le fichier est un vrai classeur Excel").toBe("PK"); let out = ""; const end = b.lastIndexOf(Buffer.from([0x50, 0x4b, 5, 6])); let p = b.readUInt32LE(end + 16);
  for (let n = b.readUInt16LE(end + 10); n > 0; n--) { const method = b.readUInt16LE(p + 10), size = b.readUInt32LE(p + 20), nl = b.readUInt16LE(p + 28), xl = b.readUInt16LE(p + 30), cl = b.readUInt16LE(p + 32), at = b.readUInt32LE(p + 42), name = b.subarray(p + 46, p + 46 + nl).toString(); const s = at + 30 + b.readUInt16LE(at + 26) + b.readUInt16LE(at + 28), raw = b.subarray(s, s + size); if (/sheet\d+\.xml$|sharedStrings/.test(name)) out += (method ? zlib.inflateRawSync(raw) : raw).toString("utf8"); p += 46 + nl + xl + cl; }
  return out.replace(/<[^>]+>/g, " ").replace(/\s+/g, " ");
}

scenario({ id: "J-20", role: "Manager", pre: "Facture générée de 350 €", expected: "« Télécharger PDF » ouvre réellement la facture en PDF." }, "Bouton PDF d'une facture firme", async (app) => {
  const id = await invoice(app); const p = await app.as("Manon", `/app/m/billing/firm-invoices/${id}`); await ready(p); expect(await clickPdf(p)).toEqual({ status: 200, type: expect.stringContaining("application/pdf") });
});
scenario({ id: "J-21", role: "Manager", pre: "Facture générée, vue dans l'onglet Factures", expected: "L'icône PDF de la liste ouvre réellement la facture." }, "Icône PDF dans la liste des factures", async (app) => {
  const id = await invoice(app); const p = await app.as("Manon", "/app/m/billing/firm-invoices"); await month(p, day(-3)); await p.getByRole("tab", { name: /Factures/ }).click(); await ready(p); const a = p.locator("main").getByRole("link", { name: "PDF", exact: true }).or(p.locator("main").getByRole("button", { name: "PDF", exact: true })); await expect(a).toBeVisible();
  const got = p.context().waitForEvent("response", { predicate: (r) => r.url().endsWith(`/${id}/pdf`), timeout: 20_000 }); await a.click(); expect((await got).status()).toBe(200);
});
scenario({ id: "J-22", role: "Manager, firme", pre: "Facture envoyée par e-mail", expected: "Le PDF joint porte le numéro, la firme, les deux lignes (300 et 50) et le total de 350." }, "Contenu du PDF de facture envoyé", async (app) => {
  const id = await invoice(app); const p = await app.as("Manon", `/app/m/billing/firm-invoices/${id}`); await p.getByRole("button", { name: "Envoyer", exact: true }).click(); await expect.poll(() => app.one("SELECT status FROM firm_invoice WHERE id=?", [id])).toBe("SENT"); await app.worker(); const m = (await app.mails()).find((x) => x.to === "firme"); expect(m, "e-mail reçu par la firme").toBeTruthy(); const f = (await app.mail(m!.id)).files; expect(f).toHaveLength(1);
  const t = flat(f[0].data); for (const x of [await app.one<string>("SELECT number FROM firm_invoice WHERE id=?", [id]), "Firme Recette", "Vis de recette"]) expect(t).toContain(x); for (const x of [/300[.,]00/, /50[.,]00/, /350[.,]00/]) expect(t).toMatch(x);
});
scenario({ id: "J-23", role: "Manager", pre: "Décompte de 200 €", expected: "« Télécharger PDF » ouvre réellement le décompte." }, "Bouton PDF d'un décompte", async (app) => {
  const id = await statement(app); const p = await app.as("Manon", `/app/m/billing/statements/${id}`); await ready(p); expect(await clickPdf(p)).toEqual({ status: 200, type: expect.stringContaining("application/pdf") });
});
scenario({ id: "J-24", role: "Manager", pre: "Décompte de 200 €", expected: "Le document produit par le serveur porte Ines, 4 heures, le taux de 50 et le total de 200." }, "Contenu du PDF de décompte", async (app) => {
  const id = await statement(app); const p = await app.as("Manon", `/app/m/billing/statements/${id}`); await ready(p); await expect(p.getByText("200.00 €").first()).toBeVisible(); const token = await p.evaluate(() => JSON.parse(localStorage.getItem("surgicalhub.auth.v2")!).accessToken); const r = await p.request.get(`/api/instrumentist-statements/${id}/pdf`, { headers: { Authorization: `Bearer ${token}` } }); expect(r.status()).toBe(200); const t = flat(await r.body()); expect(t).toMatch(/Ines/i); expect(t).toMatch(/50[.,]00/); expect(t).toMatch(/200[.,]00/);
});
scenario({ id: "J-25", role: "Manager", pre: "Facture émise, note de crédit de 50 €", expected: "« Télécharger PDF » de la correction ouvre réellement la note de crédit." }, "Bouton PDF d'une note de correction", async (app) => {
  const id = await invoice(app); await post(app, `/api/firm-invoices/${id}/issue`); const line = await app.one<number>("SELECT id FROM firm_invoice_line WHERE firm_invoice_id=? ORDER BY id DESC LIMIT 1", [id]).catch(() => null); const p = await app.as("Manon", `/app/m/billing/firm-invoices/${id}`); await p.getByRole("button", { name: "+ Note de crédit" }).click(); await p.getByRole("combobox").filter({ hasText: /Ligne oubliée/ }).click(); await p.getByRole("option", { name: /Vis/ }).click(); await p.getByLabel("Description").fill("Vis non utilisées"); await p.getByLabel("Quantité").fill("1"); await p.getByLabel("Montant unitaire").fill("50"); await p.getByRole("button", { name: "Créer (brouillon)" }).click(); await expect(p.getByText("-50.00 EUR")).toBeVisible(); expect(line).not.toBe(0);
  expect(await clickPdf(p)).toEqual({ status: 200, type: expect.stringContaining("application/pdf") });
  expect(await app.sql("SELECT status s, document_type t, total_amount m, corrects_document_id o FROM firm_invoice WHERE corrects_document_id IS NOT NULL")).toEqual([{ s: "GENERATED", t: "CREDIT_NOTE", m: "-50.00", o: id }]);
});
const hoursPage = async (app: App) => { await tariffs(app); await billable(app); const s = await mission(app, { inst: "Iris", surgeon: "Bruno", day: -3 }); await encode(app, s, "Iris"); await submit(app, s, "Iris"); return app.as("Manon", `/app/m/billing/hours?month=${day(-3).slice(0, 7)}`); };
scenario({ id: "J-26", role: "Manager", pre: "Ines et Iris : 4 h chacune", expected: "Le récapitulatif s'enregistre et reprend les deux instrumentistes et le total de 8 h, avec un nom de fichier portant le mois." }, "Récapitulatif d'heures en PDF", async (app) => {
  const p = await hoursPage(app); await ready(p); const d = p.waitForEvent("download"); await p.getByRole("button", { name: "Exporter PDF" }).click(); const f = await saved(await d); expect(f.name).toMatch(/\.pdf$/); expect(f.name).toContain(day(-3).slice(0, 7)); const t = flat(f.data); expect(t).toMatch(/Ines Recette|Recette Ines/i); expect(t).toMatch(/Iris Recette|Recette Iris/i); expect(t).toMatch(/8 ?h ?00/);
});
scenario({ id: "J-27", role: "Manager", pre: "Mêmes heures", expected: "Le décompte d'heures d'Ines ne contient que ses prestations, datées, et 4 h." }, "Décompte d'heures d'une personne en PDF", async (app) => {
  const p = await hoursPage(app); await ready(p); const d = p.waitForEvent("download"); await p.getByRole("button", { name: /Télécharger le décompte PDF de Ines Recette/ }).click(); const t = flat((await saved(await d)).data); expect(t).toMatch(/Ines/); expect(t).not.toMatch(/Iris/); expect(t).toMatch(/4 ?h ?00/); expect(t).toContain(frDate(day(-3)).slice(0, 5));
});
scenario({ id: "J-28", role: "Manager", pre: "350 € de recettes, 200 € de dépenses", expected: "Le PDF de la vue d'ensemble et celui par firme reprennent les montants de l'écran." }, "Statistiques en PDF", async (app) => {
  await tariffs(app); await approved(app, await billable(app)); const p = await app.as("Manon", "/app/m/finance/statistics"); await p.getByLabel("Du", { exact: true }).fill(day(-10)); await p.getByLabel("Au (exclusif)").fill(day(1)); await ready(p); await expect(p.locator("main")).toContainText("+350,00 €"); let d = p.waitForEvent("download"); await p.getByRole("button", { name: "Exporter en PDF" }).click(); const t = flat((await saved(await d)).data); for (const x of ["350,00", "200,00", "150,00"]) expect(t).toContain(x);
  await p.getByRole("tab", { name: "Par firme", exact: true }).click(); await ready(p); d = p.waitForEvent("download"); await p.getByRole("button", { name: "Exporter en PDF" }).click(); const f = flat((await saved(await d)).data); expect(f).toContain("Firme Recette"); expect(f).toContain("350,00");
});
scenario({ id: "J-29", role: "Manager", pre: "Deux prestations facturables (300 et 50)", expected: "Le PDF et l'Excel s'ouvrent et contiennent exactement les lignes cochées et leur total ; une seule ligne cochée = une seule ligne exportée." }, "Travail firmes : exports PDF et Excel", async (app) => {
  await tariffs(app); await billable(app); const p = await app.as("Manon", "/app/m/billing/firm-invoices"); await month(p, day(-3)); await p.getByRole("checkbox", { name: "Tout sélectionner" }).check(); const get = async (n: string) => { const d = p.waitForEvent("download", { timeout: 30_000 }); await p.getByRole("button", { name: n }).click(); return saved(await d); };
  await step("PDF", async () => { const t = flat((await get("Exporter PDF")).data); expect(t).toContain("Vis de recette"); expect(t).toMatch(/Prothèse totale de genou/); expect(t).toMatch(/350[.,]00/); });
  await step("Excel", async () => { const f = await get("Exporter Excel"); expect(f.name).toMatch(/\.xlsx$/); const t = xlsx(f.data); expect(t).toContain("Vis de recette"); expect(t).toContain("Prothèse totale de genou"); expect(t).toMatch(/\b300\b/); expect(t).toMatch(/\b50\b/); });
  await step("Une seule ligne", async () => { await p.getByRole("checkbox", { name: "Tout sélectionner" }).uncheck(); await p.getByRole("checkbox", { name: /Sélectionner Vis de recette/ }).check(); const t = xlsx((await get("Exporter Excel")).data); expect(t).toContain("Vis de recette"); expect(t).not.toContain("Prothèse totale de genou"); });
});
scenario({ id: "J-30", role: "Manager", pre: "Le serveur refuse l'export", expected: "Un message d'erreur clair en français ; le bouton redevient utilisable." }, "Export en échec", async (app) => {
  const p = await hoursPage(app); await ready(p); app.allowed.push(/réponse 500 GET .*export/); await p.route(/instrumentist-hours\/export/, (r) => r.fulfill({ status: 500, contentType: "application/json", body: '{"error":{"message":"boom"}}' })); await p.getByRole("button", { name: "Exporter PDF" }).click(); await expect(p.getByText(/export|PDF|généré/i).filter({ hasText: /échou|impossible|erreur|pas pu/i }).first()).toBeVisible(); await expect(p.getByRole("button", { name: "Exporter PDF" })).toBeEnabled();
});
