// results/ (version testée) + results-avant/ (version de référence, facultatif) + anomalies.json → rapport/ (index.html, matrice.json, captures/).
// Une ligne par scénario et par navigateur. Un défaut connu (lib/rapide.mjs, CONNUS) a le statut CONNU, avec sa référence au backlog.
// Code de sortie 1 si un scénario échoue, manque, ou n'est pas joué sans être dans NON_JOUES.
import fs from "node:fs";
import path from "node:path";
import { CONNUS, NON_JOUES } from "../lib/rapide.mjs";
const read = (f) => JSON.parse(fs.readFileSync(f, "utf8"));
const rows = [];
if (!fs.existsSync("results")) { console.log("AUCUN RÉSULTAT"); process.exit(1); }
for (const p of fs.readdirSync("results")) if (p !== "preuves" && fs.statSync(path.join("results", p)).isDirectory()) for (const f of fs.readdirSync(path.join("results", p))) rows.push(read(path.join("results", p, f)));
const before = (r) => { const f = path.join("results-avant", r.project, `${r.id}.json`); return fs.existsSync(f) ? read(f).status : ""; };
const { anomalies, reserves, contexte } = read("anomalies.json");
const order = (id) => id.replace(/(\D+)(\d+)/, (_, a, n) => a + n.padStart(4, "0"));
const PROJ = ["chromium", "firefox", "webkit", "mobile", "tablet"];
rows.sort((a, b) => order(a.id).localeCompare(order(b.id)) || PROJ.indexOf(a.project) - PROJ.indexOf(b.project));
const out = "rapport", caps = path.join(out, "captures");
fs.rmSync(out, { recursive: true, force: true }); fs.mkdirSync(caps, { recursive: true });
const matrice = rows.map((r) => ({
  id: r.id, m: r.id[0], p: r.project, t: r.title, r: r.role, pre: r.pre ?? "", s: r.steps, e: r.expected,
  o: r.status === "PASS" ? "Conforme au résultat attendu." : r.observed.split("\nCall log")[0].slice(0, 500), st: r.status, av: before(r), bl: CONNUS[r.id]?.ticket ?? NON_JOUES[r.id] ?? "", nc: r.nonControle ?? "", d: Math.round(r.durationMs / 1000),
  a: anomalies.filter((a) => a.scenarios.includes(r.id)).map((a) => a.id), f: r.file, pr: r.evidence.length,
}));
for (const a of anomalies) if (a.capture) { if (fs.existsSync(a.capture)) fs.copyFileSync(a.capture, path.join(caps, `${a.id}.png`)); else { console.log("capture absente", a.id, a.capture); a.capture = null; } }
const orphans = matrice.filter((r) => /^(FAIL|CONNU)$/.test(r.st) && !r.a.length).map((r) => `${r.id}/${r.p}`);
const neufs = matrice.filter((r) => r.st === "FAIL").map((r) => `${r.id}/${r.p}`);
console.log("échecs (régressions à analyser) :", neufs.join(" ") || "aucun");
if (orphans.length) console.log("ÉCHECS SANS ANOMALIE :", orphans.join(" "));
const stale = anomalies.filter((a) => a.scenarios.length && !matrice.some((r) => (/^(FAIL|CONNU)$/.test(r.st) || r.av === "FAIL") && r.a.includes(a.id))).map((a) => a.id);
if (stale.length) console.log("ANOMALIES SANS ÉCHEC :", stale.join(" "));
fs.writeFileSync(path.join(out, "matrice.json"), "[\n" + matrice.map((r) => JSON.stringify(r)).join(",\n") + "\n]");
const json = (x) => JSON.stringify(x).replace(/</g, "\\u003c");
fs.writeFileSync(path.join(out, "index.html"), fs.readFileSync("stack/rapport.html", "utf8").replace("/*DONNEES*/", () => `const anomalies=${json(anomalies)},reserves=${json(reserves)},contexte=${json(contexte)};`));
const n = (s) => matrice.filter((r) => r.st === s).length;
console.log(`${matrice.length} exécutions, ${new Set(matrice.map((r) => r.id)).size} scénarios : ${n("PASS")} PASS, ${n("FAIL")} FAIL, ${n("CONNU")} CONNU, ${n("NOT RUN") + n("BLOCKED")} NOT RUN`);
for (const r of matrice.filter((r) => r.st === "CONNU")) console.log(`  anomalie connue ${r.bl} : ${r.id} (${r.p}) ${r.t}`);
for (const r of matrice.filter((r) => /NOT RUN|BLOCKED/.test(r.st))) console.log(`  non joué ${r.bl || "SANS SUIVI"} : ${r.id} (${r.p}) ${r.t}`);
const interdits = matrice.filter((r) => /NOT RUN|BLOCKED/.test(r.st) && !NON_JOUES[r.id]).map((r) => `${r.id}/${r.p}`);
if (interdits.length) console.log("NON JOUÉS SANS SUIVI :", interdits.join(" "));
// Liste complète établie par Playwright : un lot perdu ou un scénario sans résultat se voit.
let absents = [];
if (fs.existsSync("results/attendus.txt")) {
  const joues = new Set(matrice.map((r) => `${r.id}/${r.p}`));
  absents = [...fs.readFileSync("results/attendus.txt", "utf8").matchAll(/^\s*\[(\w+)\] › .* › (\S+) · /gm)].map((m) => `${m[2]}/${m[1]}`).filter((k) => !joues.has(k));
  console.log("scénarios attendus sans résultat :", absents.join(" ") || "aucun");
}
const nc = matrice.filter((r) => r.nc);
console.log("écritures de l'écran non relues en base :", nc.length ? "\n" + nc.map((r) => `  ${r.id}/${r.p} ${r.nc}`).join("\n") : "aucune");
if (neufs.length || interdits.length || absents.length || !matrice.length) process.exitCode = 1;
