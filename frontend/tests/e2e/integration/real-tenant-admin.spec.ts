import { readFileSync } from "node:fs";

import { expect, test, type Page } from "@playwright/test";

/*
 * REAL BACKEND browser tests for AIT-019/020 (no request mocking).
 * Same opt-in and state file as real-backend.spec.ts, plus "run": the
 * temporary-account suffix, so accounts created here are cleaned up with
 * the rest (emails e2e-<label>-<run>@example.test). Never run against
 * production.
 */

interface Account {
  email: string;
  password: string;
  name: string;
}

interface RealState {
  run: string;
  multi: Account;
  student: Account;
  admin: Account;
  alpha: { slug: string; name: string };
  beta: { slug: string; name: string };
}

const statePath = process.env.E2E_REAL_BACKEND_STATE;
const LONG = { timeout: 45_000 };
const BACKEND_URL = process.env.E2E_REAL_BACKEND_URL ?? "http://localhost:8000";

test.skip(!statePath, "Set E2E_REAL_BACKEND_STATE to run real backend integration tests.");
test.describe.configure({ mode: "serial" });

function loadState(): RealState {
  return JSON.parse(readFileSync(statePath ?? "", "utf-8")) as RealState;
}

async function signIn(page: Page, email: string, password: string) {
  await page.goto("/login");
  await expect(page.getByLabel("Email address")).toBeEditable();
  await page.getByLabel("Email address").fill(email);
  await page.getByLabel("Password", { exact: true }).fill(password);
  await page.getByRole("button", { name: "Sign in", exact: true }).click();
}

test("owner updates tenant settings and the change persists", async ({ page }) => {
  const state = loadState();
  await signIn(page, state.multi.email, state.multi.password);
  await expect(page).toHaveURL("/workspaces", LONG);

  await page.goto(`/t/${state.alpha.slug}/owner/settings`);
  const branding = page.locator("[data-slot=card]").filter({ hasText: "Branding" });
  await expect(branding.getByLabel("Tagline")).toBeEditable(LONG);
  await branding.getByLabel("Tagline").fill(`Real backend ${state.run}`);
  await branding.getByRole("button", { name: "Save changes" }).click();
  await expect(page.getByText("Settings saved.")).toBeVisible();

  await page.reload();
  await expect(
    page.locator("[data-slot=card]").filter({ hasText: "Branding" }).getByLabel("Tagline"),
  ).toHaveValue(`Real backend ${state.run}`, LONG);

  // Platform-controlled information is read-only.
  await expect(page.getByText(state.alpha.slug, { exact: true })).toBeVisible();
});

test("owner creates a tutor; the tutor must change the temporary password", async ({ page }) => {
  test.setTimeout(120_000);
  const state = loadState();
  const email = `e2e-created-${state.run}@example.test`;

  await signIn(page, state.multi.email, state.multi.password);
  await expect(page).toHaveURL("/workspaces", LONG);
  await page.goto(`/t/${state.alpha.slug}/owner/tutors`);

  await page.getByRole("button", { name: "Add user" }).click(LONG);
  const dialog = page.getByRole("dialog");
  await dialog.getByLabel("Name").fill("Created Tutor");
  await dialog.getByLabel("Email address").fill(email);
  await dialog.getByRole("button", { name: "Create account" }).click();

  const temporary = (await dialog.getByTestId("temporary-password").textContent()) ?? "";
  expect(temporary.length).toBeGreaterThanOrEqual(12);
  await dialog.getByRole("button", { name: "Done" }).click();

  // Creating the same email again is refused without claiming the account.
  await page.getByRole("button", { name: "Add user" }).click();
  await dialog.getByLabel("Name").fill("Duplicate");
  await dialog.getByLabel("Email address").fill(email);
  await dialog.getByRole("button", { name: "Create account" }).click();
  await expect(
    dialog.getByText("This person is already a member of this tuition business."),
  ).toBeVisible();
  await dialog.getByRole("button", { name: "Cancel" }).click();

  await page.getByRole("button", { name: /Account menu for/ }).click();
  await page.getByRole("menuitem", { name: "Log out" }).click();
  await expect(page).toHaveURL("/login?reason=signed_out", LONG);

  await signIn(page, email, temporary);
  await expect(page).toHaveURL(/\/change-password/, LONG);

  // The backend refuses tenant APIs until the password is changed.
  const blocked = await page.evaluate(
    async ({ slug, base }) => {
      const response = await fetch(`${base}/api/v1/tenants/${slug}/auth/context`, {
        credentials: "include",
        headers: { Accept: "application/json" },
      });
      return { status: response.status, body: await response.json() };
    },
    { slug: state.alpha.slug, base: BACKEND_URL },
  );
  expect(blocked.status).toBe(403);
  expect(blocked.body.errors.code).toBe("PASSWORD_CHANGE_REQUIRED");

  await page.getByLabel("Current password").fill(temporary);
  await page.getByLabel("New password", { exact: true }).fill("CreatedTutor2026Pw");
  await page.getByLabel("Confirm new password").fill("CreatedTutor2026Pw");
  await page.getByRole("button", { name: "Change password" }).click();

  await expect(page).toHaveURL(`/t/${state.alpha.slug}/tutor`, LONG);
  await expect(page.getByRole("heading", { name: "Tutor dashboard" })).toBeVisible();
});

test("owner disables and re-enables the created tutor", async ({ page }) => {
  const state = loadState();
  await signIn(page, state.multi.email, state.multi.password);
  await expect(page).toHaveURL("/workspaces", LONG);
  await page.goto(`/t/${state.alpha.slug}/owner/tutors`);

  await page.getByRole("searchbox").fill("Created Tutor");
  await page.getByRole("link", { name: "Created Tutor" }).first().click(LONG);

  await page.getByRole("button", { name: "Disable access" }).click(LONG);
  await page.getByRole("dialog").getByLabel("Reason (optional)").fill("Integration test");
  await page.getByRole("dialog").getByRole("button", { name: "Disable access" }).click();
  await expect(page.getByRole("main").getByRole("button", { name: "Enable access" })).toBeVisible();

  await page.getByRole("main").getByRole("button", { name: "Enable access" }).click();
  await page.getByRole("dialog").getByRole("button", { name: "Enable access" }).click();
  await expect(
    page.getByRole("main").getByRole("button", { name: "Disable access" }),
  ).toBeVisible();

  // Owner cannot disable or demote themselves.
  await page.goto(`/t/${state.alpha.slug}/owner/tutors`);
  await page.getByRole("searchbox").fill(state.multi.name);
  await page.getByRole("link", { name: state.multi.name }).first().click(LONG);
  await expect(page.getByText("You cannot disable your own membership.").first()).toBeVisible();
  await expect(page.getByRole("button", { name: "Remove Owner role" })).toBeDisabled();
});

test("students cannot reach tenant administration", async ({ page }) => {
  const state = loadState();
  await signIn(page, state.student.email, state.student.password);
  await expect(page).toHaveURL(`/t/${state.alpha.slug}/student`, LONG);

  const status = await page.evaluate(
    async ({ slug, base }) => {
      const response = await fetch(`${base}/api/v1/tenants/${slug}/users`, {
        credentials: "include",
        headers: { Accept: "application/json" },
      });
      return response.status;
    },
    { slug: state.alpha.slug, base: BACKEND_URL },
  );
  expect(status).toBe(403);

  await page.goto(`/t/${state.alpha.slug}/owner/settings`);
  await expect(page.getByText("Access denied")).toBeVisible(LONG);
});

test("platform administrator sees the read-only tenant overview", async ({ page }) => {
  const state = loadState();
  await signIn(page, state.admin.email, state.admin.password);
  await expect(page).toHaveURL("/platform-admin", LONG);

  await page.goto("/platform-admin/tenants");
  await page.getByRole("searchbox").fill(state.run);
  await page.getByRole("link", { name: state.alpha.name }).click(LONG);
  await expect(page.getByRole("heading", { name: state.alpha.name })).toBeVisible(LONG);
  await expect(page.getByText(/Suspending, closing or provisioning/)).toBeVisible();
});
