// Démarre E2E_STACKS piles isolées (base, serveurs PHP, bundle + API sur une origine, boîte mail) et reste au premier plan.
// Prérequis : MySQL 8 sur E2E_DB_PORT, Docker (Mailpit), backend/vendor installé, clés JWT, npm run build:front.
import { spawn, spawnSync } from "node:child_process";
import http from "node:http";
import fs from "node:fs";
import path from "node:path";
import mysql from "mysql2/promise";
import { DB, mailBox, seedDb, PHP, PHP_PER_STACK, ROOT, RUN, STACKS, backendEnv, dbName, mailPort, phpPort, smtpPort, webPort } from "../lib/config.mjs";

const BACK = path.join(ROOT, "backend"), DIST = path.join(RUN, "dist");
fs.mkdirSync(RUN, { recursive: true });
if (!fs.existsSync(path.join(DIST, "index.html"))) throw new Error("Bundle absent : npm run build:front");
const php = (i, args) => {
  const r = spawnSync("php", [...PHP, ...args], { cwd: BACK, env: backendEnv(i), encoding: "utf8", maxBuffer: 1 << 28 });
  if (r.status !== 0) throw new Error(`php ${args.join(" ")}\n${(r.stdout + r.stderr).split("\n").filter((l) => !l.startsWith('{"message"')).join("\n").slice(-3000)}`);
  return r.stdout;
};
const reuse = process.env.E2E_REUSE === "1" && fs.existsSync(path.join(RUN, "tables.json")); // bases déjà construites
if (!reuse) {
const root = await mysql.createConnection({ ...DB, multipleStatements: true });

// Schéma par les migrations (une fois), puis copie dans les autres piles.
for (let i = 0; i < STACKS; i++) await root.query(`DROP DATABASE IF EXISTS \`${dbName(i)}\`; CREATE DATABASE \`${dbName(i)}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`);
php(0, ["bin/console", "doctrine:migrations:migrate", "--no-interaction", "-q"]);
php(0, ["bin/console", "messenger:setup-transports", "-q"]);
console.log(php(0, [path.join(ROOT, "e2e/stack/seed.php")]).split("\n").filter((l) => !l.startsWith("{")).join("\n").trim());
const [tables] = await root.query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema=? AND table_type='BASE TABLE'", [dbName(0)]);
const seeded = [];
for (const { t } of tables) {
  const [[{ n }]] = await root.query(`SELECT COUNT(*) n FROM \`${dbName(0)}\`.\`${t}\``);
  if (n) seeded.push(t);
}
// Base de référence : les données du seed, recopiées à chaque remise à zéro.
await root.query(`DROP DATABASE IF EXISTS ${seedDb}; CREATE DATABASE ${seedDb} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; SET foreign_key_checks=0`);
for (const t of seeded) await root.query(`CREATE TABLE ${seedDb}.\`${t}\` AS SELECT * FROM \`${dbName(0)}\`.\`${t}\``);
for (let i = 1; i < STACKS; i++) {
  for (const { t } of tables) {
    const [[row]] = await root.query(`SHOW CREATE TABLE \`${dbName(0)}\`.\`${t}\``);
    await root.query(`USE \`${dbName(i)}\`; ${row["Create Table"]}`);
    if (seeded.includes(t)) await root.query(`INSERT INTO \`${t}\` SELECT * FROM ${seedDb}.\`${t}\``);
  }
}
fs.writeFileSync(path.join(RUN, "tables.json"), JSON.stringify({ all: tables.map((x) => x.t), seeded }));
await root.end();
}

const MIME = { ".html": "text/html; charset=utf-8", ".js": "text/javascript", ".css": "text/css", ".json": "application/json", ".svg": "image/svg+xml", ".png": "image/png", ".woff2": "font/woff2", ".webp": "image/webp", ".jpg": "image/jpeg", ".ico": "image/x-icon" };
const children = []; let stopping = false;
for (let i = 0; i < STACKS; i++) {
  spawnSync("docker", ["rm", "-f", mailBox(i)]);
  const m = spawnSync("docker", ["run", "-d", "--rm", "--name", mailBox(i), "-p", `127.0.0.1:${smtpPort(i)}:1025`, "-p", `127.0.0.1:${mailPort(i)}:8025`, "axllent/mailpit:v1.29"], { encoding: "utf8" });
  if (m.status !== 0) throw new Error(m.stderr);
  php(i, ["bin/console", "cache:clear", "-q"]);
  const busy = Array(PHP_PER_STACK).fill(false), queue = [];
  for (let k = 0; k < PHP_PER_STACK; k++) {
    const log = fs.openSync(path.join(RUN, `php${i}-${k}.log`), "w");
    const launch = () => {
      const c = children[i * PHP_PER_STACK + k] = spawn("php", [...PHP, "-d", "max_execution_time=120", "-S", `127.0.0.1:${phpPort(i, k)}`, "-t", "public", "public/index.php"], { cwd: BACK, env: backendEnv(i), stdio: ["ignore", "ignore", log] });
      // Le serveur de développement de PHP peut s'arrêter net : on le signale et on le relance.
      c.on("exit", (code, signal) => { if (stopping) return; console.log(`${new Date().toISOString()} serveur PHP ${i}-${k} arrêté (${signal ?? code}), relancé`); launch(); });
    };
    launch();
  }
  const pump = () => { while (queue.length) { const k = busy.indexOf(false); if (k < 0) return; busy[k] = true; queue.shift()(k); } };
  http.createServer((req, res) => {
    if (!/^\/(api|uploads)\//.test(req.url)) {
      // Même comportement que docker/nginx/prod.conf : asset absent = 404, le reste = index.html.
      const p = path.join(DIST, decodeURIComponent(req.url.split("?")[0]));
      const file = p.startsWith(DIST) && fs.existsSync(p) && fs.statSync(p).isFile() ? p : null;
      if (!file && req.url.startsWith("/assets/")) { res.writeHead(404); return res.end(); }
      const f = file ?? path.join(DIST, "index.html");
      res.writeHead(200, { "Content-Type": MIME[path.extname(f)] ?? "application/octet-stream", "Cache-Control": req.url.startsWith("/assets/") ? "public, max-age=31536000, immutable" : "no-cache" });
      return fs.createReadStream(f).pipe(res);
    }
    const parts = [];
    req.on("data", (d) => parts.push(d)).on("end", () => {
      queue.push((k) => {
        let open = true;
        const done = () => { if (open) { open = false; busy[k] = false; pump(); } };
        const up = http.request({ host: "127.0.0.1", port: phpPort(i, k), path: req.url, method: req.method, headers: { ...req.headers, connection: "close" }, agent: false }, (r) => {
          r.on("end", done).on("close", done);
          if (res.destroyed) return r.resume(); // le navigateur est parti : on libère quand même le serveur PHP
          res.writeHead(r.statusCode, r.headers); r.pipe(res); res.on("close", () => { r.unpipe(res); r.resume(); });
        });
        up.on("error", (e) => { if (!res.headersSent) res.writeHead(502); res.end(String(e)); done(); });
        up.end(Buffer.concat(parts));
      });
      pump();
    });
  }).listen(webPort(i));
  console.log(`pile ${i} : http://localhost:${webPort(i)} · mail http://127.0.0.1:${mailPort(i)}`);
}
fs.writeFileSync(path.join(RUN, "ready"), String(process.pid));
console.log("PRÊT");
const stop = () => { stopping = true; for (const c of children) c.kill(); for (let i = 0; i < STACKS; i++) spawnSync("docker", ["rm", "-f", mailBox(i)]); process.exit(0); };
process.on("SIGINT", stop).on("SIGTERM", stop);
