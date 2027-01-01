// Bundle de production du commit courant, servi sur la même origine que l'API.
import { spawnSync } from "node:child_process";
import path from "node:path";
import { ROOT, RUN } from "../lib/config.mjs";
const r = spawnSync("npx", ["vite", "build", "--outDir", path.join(RUN, "dist"), "--emptyOutDir"], { cwd: path.join(ROOT, "frontend"), shell: true, stdio: "inherit", env: { ...process.env, VITE_API_BASE_URL: "", VITE_SENTRY_DSN: "" } });
process.exit(r.status ?? 1);
