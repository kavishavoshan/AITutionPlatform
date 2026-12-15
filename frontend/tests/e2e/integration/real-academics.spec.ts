import { readFileSync } from "node:fs";

import { expect, test, type Page } from "@playwright/test";

/*
 * REAL BACKEND browser test for AIT-021/022 (no request mocking): the
 * complete owner -> tutor -> student workflow against Laravel and the
 * isolated test database. Opt-in through E2E_REAL_BACKEND_STATE (see
 * real-backend.spec.ts). Records created here use the run suffix and are
 * removed by the provisioning script's cleanup. Never run against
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
  tutor?: Account;
  alpha: { slug: string; name: string };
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

async function signOut(page: Page) {
  await page.getByRole("button", { name: /Account menu for/ }).click();
  await page.getByRole("menuitem", { name: "Log out" }).click();
  await expect(page).toHaveURL("/login?reason=signed_out", LONG);
}

async function apiStatus(page: Page, path: string): Promise<number> {
  return page.evaluate(
    async ({ base, path: target }) => {
      const response = await fetch(`${base}/api/v1${target}`, {
        credentials: "include",
        headers: { Accept: "application/json" },
      });
      return response.status;
    },
    { base: BACKEND_URL, path },
  );
}

test("owner, tutor and student complete the classroom workflow", async ({ page }) => {
  test.setTimeout(300_000);
  const state = loadState();
  test.skip(!state.tutor, "The provisioning state has no tutor account.");
  const tutor = state.tutor!;
  const slug = state.alpha.slug;
  const pupilEmail = `e2e-pupil-${state.run}@example.test`;
  const pupilName = `E2E Pupil ${state.run}`;
  const code = `E2E${state.run}`.toUpperCase();

  // 1. Owner signs in.
  await signIn(page, state.multi.email, state.multi.password);
  await expect(page).toHaveURL("/workspaces", LONG);

  // 2. Owner registers a student and receives a one-time password.
  await page.goto(`/t/${slug}/owner/students`);
  await page.getByRole("button", { name: "Register student" }).click(LONG);
  let dialog = page.getByRole("dialog");
  await dialog.getByLabel("Name").fill(pupilName);
  await dialog.getByLabel("Email (sign-in)").fill(pupilEmail);
  await dialog.getByRole("button", { name: "Register" }).click();
  const temporary =
    (await dialog.getByTestId("temporary-password").textContent({ timeout: 30_000 })) ?? "";
  expect(temporary.length).toBeGreaterThanOrEqual(12);
  await expect(dialog.getByText(/registered as STU-/)).toBeVisible();
  await dialog.getByRole("button", { name: "Done" }).click();

  // 3. Owner creates a subject and two classes.
  await page.goto(`/t/${slug}/owner/subjects`);
  await page.getByRole("button", { name: "New subject" }).click(LONG);
  dialog = page.getByRole("dialog");
  await dialog.getByLabel("Code").fill(code);
  await dialog.getByLabel("Name").fill(`Science ${state.run}`);
  await dialog.getByRole("button", { name: "Save" }).click();
  await expect(page.getByRole("cell", { name: code, exact: true })).toBeVisible(LONG);

  const createClass = async (classCode: string, name: string) => {
    await page.goto(`/t/${slug}/owner/classes`);
    await page.getByRole("button", { name: "New class" }).click(LONG);
    const form = page.getByRole("dialog");
    await expect(form.getByRole("option", { name: new RegExp(code) })).toBeAttached(LONG);
    await form.getByLabel("Subject").selectOption({ label: `${code} — Science ${state.run}` });
    await form.getByLabel("Class code").fill(classCode);
    await form.getByLabel("Class name").fill(name);
    await form.getByLabel("Academic year").fill("2027");
    await form.getByRole("button", { name: "Save" }).click();
    await expect(page.getByRole("heading", { name })).toBeVisible(LONG);
    return page.url();
  };

  const otherClassUrl = await createClass(`${code}-B`, `Unassigned ${state.run}`);
  const classUrl = await createClass(`${code}-A`, `Grade 10 ${state.run}`);

  // 4. Owner assigns the tutor.
  await expect(page.getByRole("option", { name: tutor.name })).toBeAttached(LONG);
  await page.getByLabel("Tutor", { exact: true }).selectOption({ label: tutor.name });
  await page.getByRole("button", { name: "Assign" }).click();
  await expect(page.getByText("Tutor assigned.")).toBeVisible(LONG);

  // 5. Owner enrolls the student.
  await page.getByRole("button", { name: "Enroll students" }).click();
  dialog = page.getByRole("dialog");
  await dialog.getByRole("searchbox").fill(pupilName);
  await dialog.getByRole("checkbox", { name: new RegExp(pupilName) }).click(LONG);
  await dialog.getByRole("button", { name: "Enroll 1" }).click();
  await expect(page.getByRole("link", { name: pupilName })).toBeVisible(LONG);
  await signOut(page);

  // 6. Tutor accesses the assigned class, and only that class.
  await signIn(page, tutor.email, tutor.password);
  await expect(page).toHaveURL(new RegExp(`/t/${slug}`), LONG);
  await page.goto(`/t/${slug}/tutor/classes`);
  await expect(page.getByRole("link", { name: `Grade 10 ${state.run}` }).first()).toBeVisible(LONG);
  await expect(page.getByRole("link", { name: `Unassigned ${state.run}` })).toHaveCount(0);

  await page.goto(classUrl.replace("/owner/", "/tutor/"));
  await expect(page.getByRole("link", { name: pupilName })).toBeVisible(LONG);
  await expect(page.getByRole("button", { name: "Enroll students" })).toHaveCount(0);

  // Unauthorized: an unassigned class (modified URL) and administration APIs.
  const otherClassId = otherClassUrl.split("/").pop() ?? "";
  expect(await apiStatus(page, `/tenants/${slug}/classes/${otherClassId}`)).toBe(404);
  expect(await apiStatus(page, `/tenants/${slug}/students/import/template`)).toBe(403);
  await signOut(page);

  // 7. Student signs in and must change the temporary password.
  await signIn(page, pupilEmail, temporary);
  await expect(page).toHaveURL(/\/change-password/, LONG);
  expect(await apiStatus(page, `/tenants/${slug}/my/classes`)).toBe(403);

  await page.getByLabel("Current password").fill(temporary);
  await page.getByLabel("New password", { exact: true }).fill("PupilChosen2027Pw");
  await page.getByLabel("Confirm new password").fill("PupilChosen2027Pw");
  await page.getByRole("button", { name: "Change password" }).click();
  await expect(page).toHaveURL(`/t/${slug}/student`, LONG);

  // 8. Student sees the enrolled class.
  await page.goto(`/t/${slug}/student/classes`);
  await expect(page.getByRole("heading", { name: `Grade 10 ${state.run}` })).toBeVisible(LONG);
  await expect(page.getByText(tutor.name)).toBeVisible();

  // 9. Student is refused administration and rosters.
  const classId = classUrl.split("/").pop() ?? "";
  expect(await apiStatus(page, `/tenants/${slug}/students`)).toBe(403);
  expect(await apiStatus(page, `/tenants/${slug}/classes/${classId}/students`)).toBe(403);
  await page.goto(`/t/${slug}/owner/students`);
  await expect(page.getByText("Access denied")).toBeVisible(LONG);
});
