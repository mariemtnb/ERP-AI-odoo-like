import { expect, test, type Page } from "@playwright/test";

/*
 * Smoke tests through the real UI, API and database. They only read and
 * navigate, so they can run against a database with real data. The account is
 * the demo admin from the seed data, unless E2E_EMAIL / E2E_PASSWORD say otherwise.
 */
const EMAIL = process.env.E2E_EMAIL ?? "admin@erp.local";
const PASSWORD = process.env.E2E_PASSWORD ?? "Admin123!";

async function signIn(page: Page) {
  await page.goto("/login");
  await page.evaluate(() => localStorage.setItem("erp-lang", "fr"));
  await page.reload();
  await page.getByLabel("E-mail").fill(EMAIL);
  await page.getByLabel("Mot de passe", { exact: true }).fill(PASSWORD);
  await page.getByRole("button", { name: "Se connecter" }).click();
  // The dev server on Windows can take a while for the first sign-in.
  await expect(page).not.toHaveURL(/\/login/, { timeout: 45_000 });
}

test("wrong password stays on the login page", async ({ page }) => {
  await page.goto("/login");
  await page.evaluate(() => localStorage.setItem("erp-lang", "fr"));
  await page.reload();
  await page.getByLabel("E-mail").fill(EMAIL);
  await page.getByLabel("Mot de passe", { exact: true }).fill("not-the-password");
  await page.getByRole("button", { name: "Se connecter" }).click();
  await expect(page.locator("form p")).toBeVisible();
  await expect(page).toHaveURL(/\/login/);
});

test("signs in and opens the dashboard", async ({ page }) => {
  await signIn(page);
  await expect(page.getByText("Tableau de bord").first()).toBeVisible();
});

test("balance sheet balances and cash flow reconciles", async ({ page }) => {
  await signIn(page);
  await page.goto("/statements");
  await expect(page.getByRole("heading", { name: "États financiers" })).toBeVisible();
  await expect(page.getByText("Équilibré")).toBeVisible();
  await page.getByRole("button", { name: "Flux de trésorerie" }).click();
  await expect(page.getByText("Variation de trésorerie")).toBeVisible();
  await expect(page.getByText("Équilibré")).toBeVisible();
});

test("tax and e-invoicing pages load", async ({ page }) => {
  await signIn(page);
  for (const [path, title] of [
    ["/reports/vat", /TVA/],
    ["/declarations", /claration/],
    ["/einvoices", /El Fatoora/],
    ["/loans", /Crédits bancaires/],
  ] as const) {
    await page.goto(path);
    await expect(page.getByRole("heading", { level: 1 }).first()).toHaveText(title);
  }
});

test("Arabic switches the page to right-to-left", async ({ page }) => {
  await signIn(page);
  await page.evaluate(() => localStorage.setItem("erp-lang", "ar"));
  await page.goto("/statements");
  await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
  await expect(page.getByRole("heading", { name: "القوائم المالية" })).toBeVisible();
});

test("an API call without a token is refused with 401", async ({ request }) => {
  const api = process.env.E2E_API_URL ?? "http://localhost:8000/api/v1";
  const res = await request.get(`${api}/auth/me`);
  expect(res.status()).toBe(401);
});
