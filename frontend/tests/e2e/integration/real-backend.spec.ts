import { readFileSync } from "node:fs";

import { expect, test, type Page } from "@playwright/test";

/*
 * REAL BACKEND browser integration tests (no request mocking).
 *
 * Runs the Next.js frontend against a running Laravel backend at
 * E2E_REAL_BACKEND_URL (default http://localhost:8000) using temporary accounts. Skipped unless
 * E2E_REAL_BACKEND_STATE points to a JSON file describing those accounts:
 *
 *   { "multi":   { email, password, name },   // owner+tutor in alpha, student in beta
 *     "student": { email, password, name },   // student in alpha only
 *     "admin":   { email, password, name },   // platform admin, no memberships
 *     "alpha": { slug, name }, "beta": { slug, name },
 *     "suspended": { slug, name } }           // suspended tenant where "multi" is a member
 *
 * Never point this at production. Credentials are read from the file and are
 * never logged.
 */

interface Account {
  email: string;
  password: string;
  name: string;
}

interface TenantRef {
  slug: string;
  name: string;
}

interface RealState {
  multi: Account;
  student: Account;
  admin: Account;
  alpha: TenantRef;
  beta: TenantRef;
  suspended: TenantRef;
}

const statePath = process.env.E2E_REAL_BACKEND_STATE;
const BACKEND_URL = process.env.E2E_REAL_BACKEND_URL ?? "http://localhost:8000";

test.skip(!statePath, "Set E2E_REAL_BACKEND_STATE to run real backend integration tests.");

function loadState(): RealState {
  return JSON.parse(readFileSync(statePath ?? "", "utf-8")) as RealState;
}

async function signIn(page: Page, account: Account) {
  await page.goto("/login");
  await expect(page.getByLabel("Email address")).toBeEditable();
  await page.getByLabel("Email address").fill(account.email);
  await page.getByLabel("Password", { exact: true }).fill(account.password);
  await page.getByRole("button", { name: "Sign in", exact: true }).click();
}

async function backendStatus(page: Page, path: string): Promise<number> {
  return page.evaluate(
    async (url) =>
      (await fetch(url, { credentials: "include", headers: { Accept: "application/json" } }))
        .status,
    `${BACKEND_URL}/api/v1${path}`,
  );
}

test.describe.configure({ mode: "serial" });

test("student: login, HttpOnly session, refresh restoration, logout and old-session rejection", async ({
  page,
  context,
}) => {
  const state = loadState();
  await signIn(page, state.student);

  await expect(page).toHaveURL(`/t/${state.alpha.slug}/student`);
  await expect(page.getByRole("heading", { name: "Student dashboard" })).toBeVisible();

  const cookies = await context.cookies(BACKEND_URL);
  const session = cookies.find((cookie) => cookie.name === "ai_tuition_session");
  expect(session?.httpOnly).toBe(true);
  expect(cookies.find((cookie) => cookie.name === "XSRF-TOKEN")?.httpOnly).toBe(false);
  expect(await page.evaluate(() => document.cookie)).not.toContain("ai_tuition_session");

  const storage = await page.evaluate(() => JSON.stringify({ ...localStorage, ...sessionStorage }));
  expect(storage).not.toContain(state.student.password);

  // Session restoration after a full browser refresh.
  await page.reload();
  await expect(page.getByRole("heading", { name: "Student dashboard" })).toBeVisible();

  // Students cannot open the owner workspace.
  await page.goto(`/t/${state.alpha.slug}/owner`);
  await expect(page.getByText("Access denied")).toBeVisible();

  await page.goto(`/t/${state.alpha.slug}/student`);
  await page.getByRole("button", { name: `Account menu for ${state.student.name}` }).click();
  await page.getByRole("menuitem", { name: "Log out" }).click();

  await expect(page).toHaveURL("/login?reason=signed_out");
  expect(await backendStatus(page, "/auth/me")).toBe(401);

  // Replaying the pre-logout session cookie must not restore access.
  if (session) {
    await context.addCookies([session]);
  }
  expect(await backendStatus(page, "/auth/me")).toBe(401);

  await page.goto(`/t/${state.alpha.slug}/student`);
  await expect(page).toHaveURL(/\/login\?returnTo=/);
});

test("invalid credentials are rejected by the backend", async ({ page }) => {
  const state = loadState();
  await signIn(page, { ...state.student, password: `${state.student.password}-wrong` });

  await expect(page.getByText("The email address or password is incorrect.")).toBeVisible();
  await expect(page).toHaveURL("/login");
});

test("multi-tenant user: selection, roles, switching, suspended and forbidden tenants", async ({
  page,
}) => {
  const state = loadState();
  await signIn(page, state.multi);

  await expect(page).toHaveURL("/workspaces");
  const list = page.getByRole("list", { name: "Available workspaces" });
  await expect(list).toContainText(state.alpha.name);
  await expect(list).toContainText(state.beta.name);
  await expect(list).not.toContainText(state.suspended.name);

  await page.getByRole("link", { name: new RegExp(state.alpha.name) }).click();
  await expect(page).toHaveURL(`/t/${state.alpha.slug}/owner`);
  await expect(page.getByRole("heading", { name: "Tuition business dashboard" })).toBeVisible();

  const roles = page.getByRole("navigation", { name: "Your roles" }).first();
  await expect(roles).toContainText("Tutor workspace");
  await roles.getByRole("link", { name: "Tutor workspace" }).click();
  await expect(page.getByRole("heading", { name: "Tutor dashboard" })).toBeVisible();

  // Switch tenant.
  await page.goto("/workspaces");
  await page.getByRole("link", { name: new RegExp(state.beta.name) }).click();
  await expect(page).toHaveURL(`/t/${state.beta.slug}/student`);

  await page.goto(`/t/${state.beta.slug}/owner`);
  await expect(page.getByText("Access denied")).toBeVisible();

  await page.goto(`/t/${state.suspended.slug}`);
  await expect(page.getByText("Workspace unavailable")).toBeVisible();

  await page.goto("/platform-admin");
  await expect(page.getByText("Access denied")).toBeVisible();
});

test("session lost on the server side redirects to login as expired", async ({ page, context }) => {
  const state = loadState();
  await signIn(page, state.multi);
  await expect(page).toHaveURL("/workspaces");
  await expect(page.getByRole("link", { name: new RegExp(state.beta.name) })).toBeVisible();

  // Drop the session cookie: the backend now answers 401 for this browser.
  await context.clearCookies({ name: "ai_tuition_session" });
  await page.getByRole("link", { name: new RegExp(state.beta.name) }).click();

  await expect(page).toHaveURL(/\/login\?returnTo=.*&reason=expired/);
  await expect(
    page.getByText("Your session has expired. Please sign in again to continue."),
  ).toBeVisible();
});

test("platform administrator: platform dashboard only, no tenant data access", async ({ page }) => {
  const state = loadState();
  await signIn(page, state.admin);

  await expect(page).toHaveURL("/platform-admin");
  await expect(page.getByRole("heading", { name: "Platform dashboard" })).toBeVisible();

  await page.goto(`/t/${state.beta.slug}`);
  await expect(page.getByText("Workspace unavailable")).toBeVisible();
});
