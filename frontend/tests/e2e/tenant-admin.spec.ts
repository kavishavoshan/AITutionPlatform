import { expect, test, type Page } from "@playwright/test";

import { MockBackend, USERS } from "./support/mock-backend";
import { installTenantAdminMock } from "./support/mock-tenant-admin";

/*
 * MOCKED browser tests for AIT-019/020 tenant administration. The Laravel
 * backend is simulated; see tests/e2e/integration for real-backend tests.
 */

const NAVIGATION = { timeout: 45_000 };

// The test budget must exceed the step timeouts above: first visits compile
// routes in the dev server (same convention as academics.spec.ts).
test.describe.configure({ timeout: 90_000 });

let backend: MockBackend;

test.beforeEach(async ({ context }) => {
  backend = new MockBackend(context);
  installTenantAdminMock(backend);
  await backend.install();
});

async function signIn(page: Page, email: string, password: string) {
  await page.goto("/login");
  await expect(page.getByLabel("Email address")).toBeEditable();
  await page.getByLabel("Email address").fill(email);
  await page.getByLabel("Password", { exact: true }).fill(password);
  await page.getByRole("button", { name: "Sign in", exact: true }).click();
}

test("owner updates branding settings from the owner workspace", async ({ page }) => {
  await backend.signInAs(USERS.multi);
  await page.goto("/t/alpha-tuition/owner/settings");

  const branding = page.locator("[data-slot=card]").filter({ hasText: "Branding" });
  await expect(branding.getByLabel("Tagline")).toBeEditable(NAVIGATION);
  await branding.getByLabel("Tagline").fill("Learn with confidence");
  await branding.getByRole("button", { name: "Save changes" }).click();

  await expect(page.getByText("Settings saved.")).toBeVisible();
  const patch = backend.calls.find(
    (call) => call.method === "PATCH" && call.path === "/api/v1/tenants/alpha-tuition/settings",
  );
  expect(patch).toBeDefined();
});

test("owner creates a tutor who must change the temporary password at first sign-in", async ({
  page,
}) => {
  // Long journey across several pages (each may compile on a cold dev server).
  test.setTimeout(120_000);

  // Sign in through the form so the CSRF cookie needed for logout exists.
  await signIn(page, USERS.multi.email, USERS.multi.password);
  await expect(page).toHaveURL("/workspaces", NAVIGATION);
  await page.goto("/t/alpha-tuition/owner/tutors");

  await page.getByRole("button", { name: "Add user" }).click(NAVIGATION);
  const dialog = page.getByRole("dialog");
  await dialog.getByLabel("Name").fill("New Tutor");
  await dialog.getByLabel("Email address").fill("new.tutor@example.test");
  await dialog.getByRole("button", { name: "Create account" }).click();

  const temporary = await dialog.getByTestId("temporary-password").textContent();
  expect(temporary).toBeTruthy();
  await dialog.getByRole("button", { name: "Done" }).click();
  await expect(page.getByRole("link", { name: "New Tutor" })).toBeVisible();

  // Sign out and sign in as the new tutor with the temporary password.
  await page.getByRole("button", { name: /Account menu for/ }).click();
  await page.getByRole("menuitem", { name: "Log out" }).click();
  await expect(page).toHaveURL("/login?reason=signed_out", NAVIGATION);

  await signIn(page, "new.tutor@example.test", temporary ?? "");
  await expect(page).toHaveURL(/\/change-password/, NAVIGATION);
  await expect(page.getByText(/You must change the temporary password/)).toBeVisible();

  await page.getByLabel("Current password").fill(temporary ?? "");
  await page.getByLabel("New password", { exact: true }).fill("BrandNewPassw0rd");
  await page.getByLabel("Confirm new password").fill("BrandNewPassw0rd");
  await page.getByRole("button", { name: "Change password" }).click();

  await expect(page).toHaveURL("/t/alpha-tuition/tutor", NAVIGATION);
  await expect(page.getByRole("heading", { name: "Tutor dashboard" })).toBeVisible();
});

test("disabling access requires confirmation", async ({ page }) => {
  await backend.signInAs(USERS.multi);
  await page.goto("/t/alpha-tuition/owner/tutors");

  await page.getByRole("button", { name: "Add user" }).click(NAVIGATION);
  const dialog = page.getByRole("dialog");
  await dialog.getByLabel("Name").fill("Leaving Tutor");
  await dialog.getByLabel("Email address").fill("leaving@example.test");
  await dialog.getByRole("button", { name: "Create account" }).click();
  await dialog.getByRole("button", { name: "Done" }).click();

  await page.getByRole("link", { name: "Leaving Tutor" }).first().click();
  await page.getByRole("button", { name: "Disable access" }).click(NAVIGATION);

  const confirm = page.getByRole("dialog");
  await expect(confirm.getByText(/will immediately lose access/)).toBeVisible();
  await confirm.getByLabel("Reason (optional)").fill("Left the institute");
  await confirm.getByRole("button", { name: "Disable access" }).click();

  await expect(page.getByText("Access disabled.")).toBeVisible();
  await expect(page.getByRole("dialog")).toBeHidden();
  await expect(page.getByRole("main").getByRole("button", { name: "Enable access" })).toBeVisible();
  expect(
    backend.calls.some((call) => call.method === "POST" && call.path.endsWith("/disable")),
  ).toBe(true);
});

test("tutors cannot open owner administration pages", async ({ page }) => {
  await backend.signInAs(USERS.tutor);

  await page.goto("/t/alpha-tuition/owner/settings");
  await expect(page.getByText("Access denied")).toBeVisible(NAVIGATION);

  await page.goto("/t/alpha-tuition/tutor/settings");
  await expect(page.getByText("Page not found")).toBeVisible(NAVIGATION);

  expect(backend.calls.some((call) => call.path.endsWith("/settings"))).toBe(false);
});

test("settings page is usable on mobile and in Sinhala", async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 800 });
  await backend.signInAs(USERS.multi);
  await page.goto("/t/alpha-tuition/owner/settings");
  await expect(page.getByLabel("Tagline")).toBeVisible(NAVIGATION);

  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth > document.documentElement.clientWidth,
  );
  expect(overflow).toBe(false);

  await page.getByRole("button", { name: "සිංහල" }).last().click();
  await expect(page.getByRole("heading", { name: "ආයතන පැතිකඩ" })).toBeVisible();
});
