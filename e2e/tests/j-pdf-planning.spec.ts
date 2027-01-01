// J — PDF du planning : concordance avec la base et l'écran.
import { expect, scenario, step, choose } from "../lib/recette";
import { editor, missions } from "../lib/construction";
import { asGlobal, clearMail, living, modify, pdfLines, pdfText, publish, received, type M } from "../lib/publication";

const pdf = async (app: any, to: string, s: RegExp) => { const m = await received(app, to, s); expect(m.files).toHaveLength(1); return pdfText(m.files[0].data); };
const forSurgeon = (m: M) => [m.d, `${m.s}-${m.e}`, ...(m.inst ? [m.inst] : [])].join(" ");
const forInstrumentist = (m: M) => [m.d, `${m.s}-${m.e}`, m.surgeon, m.site].join(" ");

scenario({ id: "J-01", role: "Manager", expected: "Le PDF global contient exactement les missions de la base et de l'écran « Planning publié »." }, "PDF global multisite", async (app) => {
  const e = await publish(app); const all = await missions(app); expect(pdfLines(await pdf(app, "manon", /Déploiement confirmé/))).toEqual(all.map(asGlobal).sort());
  const rows = await living(e.page, "2027-03-01", "2027-03-31"); await expect(rows).toHaveCount(all.length); const shown = await rows.allInnerTexts(); for (const m of all) expect(shown.some((t) => [m.d.split("-").reverse().join("/"), m.surgeon, m.site, m.inst ?? ""].every((x) => t.includes(x))), JSON.stringify(m)).toBe(true);
});
scenario({ id: "J-02", role: "Chirurgiens", expected: "Le PDF de chaque chirurgien contient toutes ses missions et rien d'autre, avec le site de chacune." }, "PDF des chirurgiens", async (app) => {
  await publish(app); for (const s of ["Anne", "Bruno"]) { const t = await pdf(app, s.toLowerCase(), /Planning du/); const mine = await missions(app, `su.firstname='${s}'`); expect(pdfLines(t).map((l) => l.replace(/ (Alpha|Beta)$/, ""))).toEqual(mine.map(forSurgeon).sort()); }
  await step("Site indiqué pour un chirurgien présent sur deux sites", async () => { const t = await pdf(app, "bruno", /Planning du/); expect(t).toContain("Alpha"); expect(t).toContain("Beta"); });
});
scenario({ id: "J-03", role: "Instrumentistes", expected: "Le PDF de chaque instrumentiste contient toutes ses missions et rien d'autre." }, "PDF des instrumentistes", async (app) => {
  await publish(app); for (const i of ["Ines", "Iris"]) expect(pdfLines(await pdf(app, i.toLowerCase(), /Planning du/))).toEqual((await missions(app, `i.firstname='${i}'`)).map(forInstrumentist).sort());
});
scenario({ id: "J-04", role: "Manager", expected: "Mission modifiée, ajoutée, retirée et affectation exceptionnelle : les PDF disent la même chose que la base." }, "PDF après des ajustements de construction", async (app) => {
  const e = await editor(app); await e.select(e.row("2027-03-01")); await e.set("Chirurgien", /Carla/); await e.time(0, "09:30"); await e.remove(e.row("2027-03-02")); await e.button("Ajouter un poste").click(); await e.date("2027-03-03"); await choose(e.panel, /^Site/, /Beta/); await choose(e.panel, /^Chirurgien/, /Bruno/); await choose(e.panel, /^Instrumentiste/, /Ilan/); await e.button("Ajouter au planning").click(); await e.settled(); await e.generate(); await e.deploy(); await app.worker();
  const all = await missions(app); expect(all).toHaveLength(12); expect(pdfLines(await pdf(app, "manon", /Déploiement confirmé/))).toEqual(all.map(asGlobal).sort());
  expect(pdfLines(await pdf(app, "carla", /Planning du/)).map((l) => l.replace(/ (Alpha|Beta)$/, ""))).toEqual(["2027-03-01 09:30-13:00 Ines"]); expect(pdfLines(await pdf(app, "ilan", /Planning du/))).toEqual(["2027-03-03 08:00-13:00 Bruno Beta"]);
});
scenario({ id: "J-05", role: "Manager", expected: "Le PDF envoyé après une modification contient le planning à jour, sans la mission annulée." }, "PDF après modification et annulation", async (app) => {
  const e = await publish(app); await clearMail(app); await modify(e.page); await e.row("2027-03-01").click(); await e.page.getByLabel("Début").first().fill("09:00"); await e.row("2027-03-08").click(); await e.page.getByRole("button", { name: /Annuler (la|cette) mission/ }).first().click(); await e.button("Redéployer").click(); await expect(e.page.getByText(/Planning mis à jour/).first()).toBeVisible(); await app.worker();
  const mine = await missions(app, "i.firstname='Ines' AND m.status<>'CANCELLED'"); expect(mine).toHaveLength(4); const t = await pdf(app, "ines", /Modification/); expect(pdfLines(t)).toEqual(mine.map(forInstrumentist).sort());
});
