// Écrit results/<projet>/<id>.json : identifiant, module, rôle, préconditions, étapes, attendu, observé, statut, preuves.
import fs from "node:fs";
import path from "node:path";
/** Copie les preuves hors de test-results/, que Playwright vide à chaque exécution. */
function keep(project, id, attachments, status) {
  const dir = path.join(process.env.E2E_RESULTS ?? "results", "preuves", project, id); fs.rmSync(dir, { recursive: true, force: true });
  return attachments.filter((x) => x.path && fs.existsSync(x.path) && (/\.png$/.test(x.path) || status !== "PASS")).map((x) => {
    fs.mkdirSync(dir, { recursive: true }); const f = path.join(dir, path.basename(x.path).replace(/-[0-9a-f]{40}(?=\.)/, ""));
    fs.copyFileSync(x.path, f); return f.replaceAll("\\", "/");
  });
}
export default class RecetteReporter {
  onError(e) { console.log(`ERREUR ${(e.message ?? "").slice(0, 800)}`); }
  onTestEnd(test, result) {
    const a = Object.fromEntries(test.annotations.concat(result.annotations ?? []).filter((x) => x.type.startsWith("r:")).map((x) => [x.type.slice(2), x.description]));
    if (!a.id) return;
    const project = test.parent.project()?.name ?? "";
    const steps = [];
    const walk = (list) => { for (const s of list) { if (s.category === "test.step") steps.push((s.error ? "✗ " : "") + s.title); else walk(s.steps ?? []); } };
    walk(result.steps);
    const strip = (s) => (s ?? "").replace(/\u001b\[[0-9;]*m/g, "");
    const status = a.blocked ? "BLOCKED" : result.status === "skipped" ? "NOT RUN" : result.status === "passed" ? (test.expectedStatus === "failed" ? "FAIL" : "PASS") : test.expectedStatus === "failed" && result.status === "failed" ? "FAIL" : "FAIL";
    const out = {
      ...a, title: test.title.replace(/^\S+ · /, ""), project, steps, status, durationMs: result.duration, retry: result.retry,
      observed: status === "PASS" ? (a.observed ?? "Conforme au résultat attendu.") : strip(result.errors.map((e) => e.message).join("\n")).slice(0, 1500) || a.blocked || a.reason || "",
      evidence: keep(project, a.id, result.attachments, status),
      file: `tests/${test.titlePath()[2]}`, at: new Date().toISOString(),
    };
    const dir = path.join(process.env.E2E_RESULTS ?? "results", project); fs.mkdirSync(dir, { recursive: true });
    fs.writeFileSync(path.join(dir, `${a.id}.json`), JSON.stringify(out, null, 1));
    console.log(`${status.padEnd(8)}${a.id.padEnd(9)}${project.padEnd(10)}${(result.duration / 1000).toFixed(1).padStart(5)} s  ${out.title}${status === "FAIL" ? `\n         ${out.observed.split("\n").slice(0, 6).join("\n         ")}` : ""}`);
  }
}
