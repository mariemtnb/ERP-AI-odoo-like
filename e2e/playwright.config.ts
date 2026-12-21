import { defineConfig } from "@playwright/test";

/**
 * Runs against the stack already started by start.bat (frontend on :5173).
 * Uses the Edge or Chrome installed on the machine, so no browser download:
 *   E2E_CHANNEL=chrome npm test      (default: msedge)
 *   E2E_BASE_URL=https://erp.example.tn npm test
 */
export default defineConfig({
  testDir: "./tests",
  timeout: 60_000,
  expect: { timeout: 15_000 },
  fullyParallel: false,
  retries: 0,
  reporter: [["list"]],
  use: {
    baseURL: process.env.E2E_BASE_URL ?? "http://localhost:5173",
    channel: process.env.E2E_CHANNEL ?? "msedge",
    headless: true,
    locale: "fr-FR",
    screenshot: "only-on-failure",
    trace: "retain-on-failure",
  },
});
