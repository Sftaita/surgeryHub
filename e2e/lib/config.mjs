import path from "node:path";
import { fileURLToPath } from "node:url";

export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../..");
export const RUN = path.join(ROOT, "e2e/.run");
export const STACKS = Number(process.env.E2E_STACKS ?? 4);
/** Première pile utilisée : plusieurs exécutions peuvent se partager les piles (E2E_OFFSET + E2E_WORKERS). */
export const OFFSET = Number(process.env.E2E_OFFSET ?? 0);
/** Décale ports et bases : deux versions du code peuvent tourner côte à côte. */
export const BASE = Number(process.env.E2E_BASE ?? 0);
export const seedDb = BASE ? `surgicalhub_seed${BASE}_e2e` : "surgicalhub_seed_e2e";
export const mailBox = (i) => `sh_e2e_mail${BASE + i}`;
export const PHP_PER_STACK = Number(process.env.E2E_PHP ?? 2);
export const DB = { host: "127.0.0.1", port: Number(process.env.E2E_DB_PORT ?? 3342), user: process.env.E2E_DB_USER ?? "root", password: process.env.E2E_DB_PASSWORD ?? "" };
/** Toujours suffixée « _e2e » : le seed et la remise à zéro refusent toute autre base. */
export const dbName = (i) => `surgicalhub_r${BASE + i}_e2e`;
export const webPort = (i) => 5200 + BASE + i;
export const phpPort = (i, k) => 8300 + (BASE + i) * 10 + k;
export const smtpPort = (i) => 1100 + BASE + i;
export const mailPort = (i) => 8100 + BASE + i;
export const baseURL = (i) => `http://localhost:${webPort(i)}`;

/** Environnement du backend d'une pile : mode production, e-mails captés, aucune intégration externe. */
export function backendEnv(i) {
  const auth = DB.password ? `${DB.user}:${encodeURIComponent(DB.password)}` : DB.user;
  return {
    ...process.env, APP_ENV: "prod", APP_DEBUG: "0", SENTRY_DSN: "",
    APP_CACHE_DIR: path.join(RUN, `cache${i}`).replaceAll("\\", "/"),
    DATABASE_URL: `mysql://${auth}@${DB.host}:${DB.port}/${dbName(i)}?serverVersion=8.0.32&charset=utf8mb4`,
    MESSENGER_TRANSPORT_DSN: "doctrine://default?auto_setup=0",
    MAILER_DSN: `smtp://127.0.0.1:${smtpPort(i)}`, MAIL_SAFE_MODE: "on", MAIL_SAFE_LOCAL_SINKS: `127.0.0.1:${smtpPort(i)}`, MAIL_SAFE_DELIVERY_MODE: "capture",
    FRONTEND_URL: baseURL(i),
  };
}
export const PHP = ["-d", "variables_order=EGPCS", "-d", "memory_limit=512M"];
