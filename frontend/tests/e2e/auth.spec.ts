import { expect, test, type Page } from "@playwright/test";

import { MockBackend, USERS } from "./support/mock-backend";

/*
 * MOCKED browser tests: the Laravel backend is simulated by MockBackend.
 * They verify frontend behavior in a real browser (routing, guards, Axios
 * XSRF header handling, UI states) but do not prove real Sanctum integration.
 */

let backend: MockBackend;

// After sign-in the app may navigate twice (/t/[slug] -> /t/[slug]/[workspace]);
// on a cold dev server each hop can include on-demand route compilation.
const NAVIGATION = { timeout: 45_000 };

// The test budget must exceed the step timeouts above: first visits compile
// routes in the dev server (same convention as academics.spec.ts).
test.describe.configure({ timeout: 90_000 });

test.beforeEach(async ({ context }) => {
  backend = new MockBackend(context);
  await backend.install();
});

async function signIn(page: Page, email: string, password: string) {
  // The form renders only after client-side session restoration (hydrated).
  await expect(page.getByLabel("Email address")).toBeEditable();
  await page.getByLabel("Email address").fill(email);
  await page.getByLabel("Password", { exact: true }).fill(password);
  await page.getByRole("button", { name: "Sign in", exact: true }).click();
}

test("guest is redirected to login and returned to the requested page after sign-in", async ({
  page,
}) => {
  await page.goto("/t/alpha-tuition/tutor/examinations");

  await expect(page).toHaveURL(/\/login\?returnTo=%2Ft%2Falpha-tuition%2Ftutor%2Fexaminations$/);
  await expect(
    page.getByRole("heading", { level: 1, name: "Examinations", exact: true }),
  ).toHaveCount(0);

  await signIn(page, USERS.tutor.email, USERS.tutor.password);

  await expect(page).toHaveURL("/t/alpha-tuition/tutor/examinations", NAVIGATION);
  // Tutors now land on the real examinations module (AIT-023).
  await expect(
    page.getByRole("heading", { level: 1, name: "Examinations", exact: true }),
  ).toBeVisible();
});

test("login initializes CSRF first and sends the XSRF header with credentials", async ({
  page,
}) => {
  await page.goto("/login");
  await signIn(page, USERS.tutor.email, USERS.tutor.password);

  await expect(page).toHaveURL("/t/alpha-tuition/tutor", NAVIGATION);

  const paths = backend.calls.map((call) => `${call.method} ${call.path}`);
  const csrfIndex = paths.indexOf("GET /sanctum/csrf-cookie");
  const loginIndex = paths.indexOf("POST /api/v1/auth/login");

  expect(csrfIndex).toBeGreaterThanOrEqual(0);
  expect(loginIndex).toBeGreaterThan(csrfIndex);

  const login = backend.callsTo("/api/v1/auth/login")[0];
  expect(login?.headers["x-xsrf-token"]).toBeTruthy();
  expect(login?.headers["authorization"]).toBeUndefined();

  const storage = await page.evaluate(() => JSON.stringify({ ...localStorage, ...sessionStorage }));
  expect(storage).not.toContain(USERS.tutor.password);
  expect(storage).not.toContain("csrf-");
});

test("invalid credentials show feedback and do not sign in", async ({ page }) => {
  await page.goto("/login");
  await signIn(page, USERS.tutor.email, "wrong-password");

  await expect(page.getByText("The email address or password is incorrect.")).toBeVisible();
  await expect(page).toHaveURL("/login");
  expect(backend.callsTo("/api/v1/auth/login")).toHaveLength(1);
});

test("single-tenant user lands on their role dashboard", async ({ page }) => {
  await page.goto("/login");
  await signIn(page, USERS.student.email, USERS.student.password);

  await expect(page).toHaveURL("/t/alpha-tuition/student", NAVIGATION);
  await expect(page.getByRole("heading", { name: "Student dashboard" })).toBeVisible();
});

test("multi-tenant user chooses a tenant and switches between tenants", async ({ page }) => {
  await page.goto("/login");
  await signIn(page, USERS.multi.email, USERS.multi.password);

  await expect(page).toHaveURL("/workspaces", NAVIGATION);
  await page.getByRole("link", { name: /Alpha Tuition/ }).click();

  await expect(page).toHaveURL("/t/alpha-tuition/owner", NAVIGATION);
  await expect(page.getByRole("heading", { name: "Tuition business dashboard" })).toBeVisible();

  await page.getByRole("button", { name: "Account menu for Kamala Silva" }).click();
  await page.getByRole("menuitem", { name: "Switch workspace" }).click();

  await expect(page).toHaveURL("/workspaces", NAVIGATION);
  await page.getByRole("link", { name: /Beta Academy/ }).click();

  await expect(page).toHaveURL("/t/beta-academy/student", NAVIGATION);
  await expect(page.getByRole("heading", { name: "Student dashboard" })).toBeVisible();
});

test("direct navigation to an unauthorized role dashboard is denied", async ({ page }) => {
  await backend.signInAs(USERS.student);
  await page.goto("/t/alpha-tuition/owner");

  await expect(page.getByText("Access denied")).toBeVisible();
  await expect(page.getByText("Tuition business dashboard")).toHaveCount(0);
});

test("inaccessible tenant slugs show the unavailable state", async ({ page }) => {
  await backend.signInAs(USERS.tutor);
  await page.goto("/t/beta-academy");

  await expect(page.getByText("Workspace unavailable")).toBeVisible();
});

test("logout calls the backend and protected pages then require sign-in", async ({ page }) => {
  await page.goto("/login");
  await signIn(page, USERS.tutor.email, USERS.tutor.password);
  await expect(page).toHaveURL("/t/alpha-tuition/tutor", NAVIGATION);

  await page.getByRole("button", { name: "Account menu for Nimal Perera" }).click();
  await page.getByRole("menuitem", { name: "Log out" }).click();

  await expect(page).toHaveURL("/login?reason=signed_out");
  await expect(page.getByText("You have been signed out.")).toBeVisible();
  expect(backend.callsTo("/api/v1/auth/logout")).toHaveLength(1);

  await page.goto("/t/alpha-tuition/tutor");
  await expect(page).toHaveURL(/\/login\?returnTo=/);
});

test("session expiry during client navigation shows the expired notice", async ({ page }) => {
  await backend.signInAs(USERS.multi);
  await page.goto("/workspaces");
  await expect(page.getByRole("link", { name: /Beta Academy/ })).toBeVisible();

  backend.expireSession();
  await page.getByRole("link", { name: /Beta Academy/ }).click();

  await expect(page).toHaveURL(/\/login\?returnTo=%2Ft%2Fbeta-academy&reason=expired/);
  await expect(
    page.getByText("Your session has expired. Please sign in again to continue."),
  ).toBeVisible();
});

test("unsafe return URLs are ignored after sign-in", async ({ page }) => {
  await page.goto("/login?returnTo=https%3A%2F%2Fevil.example%2Fphish");
  await signIn(page, USERS.tutor.email, USERS.tutor.password);

  await expect(page).toHaveURL("/t/alpha-tuition/tutor", NAVIGATION);
});

test("network failure while restoring the session is not treated as a logout", async ({ page }) => {
  backend.overrides.set("/api/v1/auth/me", (route) => route.abort("connectionrefused"));
  await page.goto("/t/alpha-tuition/tutor");

  await expect(page.getByText("Unable to verify access")).toBeVisible();
  await expect(page).toHaveURL("/t/alpha-tuition/tutor", NAVIGATION);

  backend.overrides.delete("/api/v1/auth/me");
  await backend.signInAs(USERS.tutor);
  await page.getByRole("button", { name: "Try again" }).click();

  await expect(page.getByRole("heading", { name: "Tutor dashboard" })).toBeVisible();
});

test("rate-limited login shows retry guidance", async ({ page }) => {
  backend.overrides.set("/api/v1/auth/login", async (route, request) => {
    await route.fulfill({
      status: 429,
      contentType: "application/json",
      headers: {
        "access-control-allow-origin": request.headers()["origin"] ?? "",
        "access-control-allow-credentials": "true",
        "access-control-expose-headers": "Retry-After",
        "retry-after": "30",
      },
      body: JSON.stringify({
        success: false,
        message: "Too many requests.",
        data: null,
        meta: null,
        errors: { code: "RATE_LIMIT_EXCEEDED", fields: null },
        request_id: "01KCE2EREQAEST0000000000AA",
      }),
    });
  });

  await page.goto("/login");
  await signIn(page, USERS.tutor.email, USERS.tutor.password);

  await expect(page.getByText("Too many attempts. Please try again in 30 seconds.")).toBeVisible();
});

test("login page supports Sinhala", async ({ page }) => {
  await page.goto("/login");
  await expect(page.getByLabel("Email address")).toBeVisible();
  await page.getByRole("button", { name: "සිංහල" }).click();

  await expect(page.getByRole("heading", { name: "පිවිසෙන්න" })).toBeVisible();
  await expect(page.locator("html")).toHaveAttribute("lang", "si");
});

for (const width of [320, 375]) {
  test(`login page is usable on mobile (${width}px)`, async ({ page }) => {
    await page.setViewportSize({ width, height: 740 });
    await page.goto("/login");

    await expect(page.getByLabel("Email address")).toBeVisible();
    await expect(page.getByRole("button", { name: "Sign in", exact: true })).toBeVisible();

    const overflow = await page.evaluate(
      () => document.documentElement.scrollWidth > document.documentElement.clientWidth,
    );
    expect(overflow).toBe(false);

    // Brand, language switcher and theme toggle stay on one header row.
    const header = await page.locator("header").first().boundingBox();
    expect(header?.height ?? Infinity).toBeLessThanOrEqual(72);
  });
}
