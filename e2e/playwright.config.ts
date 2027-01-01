import { defineConfig, devices } from "@playwright/test";
import { OFFSET, STACKS } from "./lib/config.mjs";
import { RAPIDE } from "./lib/rapide.mjs";

const rapide = process.env.E2E_SUITE === "rapide";

export default defineConfig({
  testDir: "tests", outputDir: `test-results/pile${OFFSET}`, timeout: 90_000, expect: { timeout: 10_000 },
  fullyParallel: true, workers: Number(process.env.E2E_WORKERS ?? STACKS - OFFSET), retries: 0, forbidOnly: !!process.env.CI,
  reporter: [["./lib/reporter.mjs"]],
  use: { locale: "fr-BE", timezoneId: "Europe/Brussels", actionTimeout: 10_000, trace: "retain-on-failure", viewport: { width: 1440, height: 1000 } },
  ...(rapide && { grep: new RegExp(`(^|\\s)(${RAPIDE.join("|")}) ·`) }),
  projects: [
    { name: "chromium", use: { browserName: "chromium" }, grepInvert: /@mobile-only/ },
    { name: "firefox", use: { browserName: "firefox" }, grep: /@cross/ },
    { name: "webkit", use: { browserName: "webkit" }, grep: /@cross/ },
    { name: "mobile", use: { ...devices["Pixel 7"] }, grep: /@mobile/ },
    { name: "tablet", use: { browserName: "chromium", viewport: { width: 820, height: 1180 }, hasTouch: true }, grep: /@mobile/ },
  ].slice(0, rapide ? 1 : undefined),
});
