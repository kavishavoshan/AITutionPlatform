import { expect, test } from "@playwright/test";

import { installAcademicMock, type AcademicMockState } from "./support/mock-academics";
import { MockBackend, USERS } from "./support/mock-backend";
import { installTenantAdminMock } from "./support/mock-tenant-admin";

/*
 * MOCKED browser tests for AIT-021/022 students, subjects and classes. The
 * Laravel backend is simulated; authorization and data rules are proven by
 * the backend feature tests and tests/e2e/integration/real-academics.spec.ts.
 */

const NAVIGATION = { timeout: 45_000 };

// Each route may compile on first visit in the dev server.
test.describe.configure({ timeout: 90_000 });

let backend: MockBackend;
let state: AcademicMockState;

test.beforeEach(async ({ context }) => {
  backend = new MockBackend(context);
  installTenantAdminMock(backend);
  state = installAcademicMock(backend);
  await backend.install();
});

test("owner registers a student and sees the temporary password once", async ({ page }) => {
  await backend.signInAs(USERS.multi);
  await page.goto("/t/alpha-tuition/owner/students");

  await page.getByRole("button", { name: "Register student" }).click(NAVIGATION);
  const dialog = page.getByRole("dialog");
  await dialog.getByLabel("Name").fill("Amali Jayasuriya");
  await dialog.getByLabel("Email (sign-in)").fill("amali@example.test");
  await dialog.getByRole("button", { name: "Register" }).click();

  await expect(dialog.getByTestId("temporary-password")).toHaveText("Mock-Temporary-Password-42");
  await dialog.getByRole("button", { name: "Done" }).click();
  await expect(page.getByTestId("temporary-password")).toHaveCount(0);
  await expect(page.getByRole("link", { name: "Amali Jayasuriya" }).first()).toBeVisible();

  const storage = await page.evaluate(() => JSON.stringify({ ...localStorage, ...sessionStorage }));
  expect(storage).not.toContain("Mock-Temporary-Password-42");
});

test("owner creates a subject and class and enrolls a student", async ({ page }) => {
  test.setTimeout(120_000);
  await backend.signInAs(USERS.multi);

  await page.goto("/t/alpha-tuition/owner/subjects");
  await page.getByRole("button", { name: "New subject" }).click(NAVIGATION);
  let dialog = page.getByRole("dialog");
  await dialog.getByLabel("Code").fill("MATH");
  await dialog.getByLabel("Name").fill("Mathematics");
  await dialog.getByRole("button", { name: "Save" }).click();
  await expect(page.getByRole("cell", { name: "MATH", exact: true })).toBeVisible();

  await page.goto("/t/alpha-tuition/owner/classes");
  await page.getByRole("button", { name: "New class" }).click(NAVIGATION);
  dialog = page.getByRole("dialog");
  await dialog.getByLabel("Subject").selectOption({ label: "MATH — Mathematics" });
  await dialog.getByLabel("Class code").fill("G10-M");
  await dialog.getByLabel("Class name").fill("Grade 10 Maths");
  await dialog.getByLabel("Academic year").fill("2027");
  await dialog.getByRole("button", { name: "Save" }).click();

  await expect(page.getByRole("heading", { name: "Grade 10 Maths" })).toBeVisible(NAVIGATION);
  await page.getByRole("button", { name: "Enroll students" }).click();
  dialog = page.getByRole("dialog");
  await dialog.getByRole("checkbox", { name: /Saman Kumara/ }).click();
  await dialog.getByRole("button", { name: "Enroll 1" }).click();

  await expect(page.getByRole("link", { name: "Saman Kumara" })).toBeVisible();
  expect(state.enrollments).toHaveLength(1);
});

test("student sees only their own classes", async ({ page }) => {
  const subject = {
    public_id: "01KCE2ESVB0000000000000099",
    code: "SCI",
    name: "Science",
    description: null,
    status: "active" as const,
  };
  const classroom = {
    public_id: "01KCE2EKA50000000000000099",
    code: "G10-S",
    name: "Grade 10 Science",
    academic_year: 2027,
    grade_level: null,
    description: null,
    status: "active" as const,
    subject,
    tutor: null,
  };
  state.subjects.push(subject);
  state.classes.push(classroom);
  state.enrollments.push({
    classroom,
    student: state.students[0]!,
    status: "active",
    enrolled_at: "2027-01-10T00:00:00+00:00",
    ended_at: null,
  });

  await backend.signInAs(USERS.student);
  await page.goto("/t/alpha-tuition/student/classes");

  await expect(page.getByRole("heading", { name: "Grade 10 Science" })).toBeVisible(NAVIGATION);
  await expect(page.getByText("STU-000001")).toBeVisible();
  // No management navigation for students.
  await expect(page.getByRole("link", { name: "Subjects" })).toHaveCount(0);
});

test("tutor cannot open the import or subject pages", async ({ page }) => {
  await backend.signInAs(USERS.tutor);

  await page.goto("/t/alpha-tuition/tutor/students");
  await expect(page.getByRole("heading", { name: "Students", exact: true })).toBeVisible(
    NAVIGATION,
  );
  await expect(page.getByRole("link", { name: "Import CSV" })).toHaveCount(0);
  await expect(page.getByRole("button", { name: "Register student" })).toHaveCount(0);

  await page.goto("/t/alpha-tuition/tutor/students/import");
  await expect(page.getByLabel("CSV file")).toHaveCount(0, NAVIGATION);
  await expect(page.getByText(/access/i).first()).toBeVisible();

  await page.goto("/t/alpha-tuition/tutor/subjects");
  await expect(page.getByRole("button", { name: "New subject" })).toHaveCount(0, NAVIGATION);
});

test("students list is usable on a phone", async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await backend.signInAs(USERS.multi);
  await page.goto("/t/alpha-tuition/owner/students");

  await expect(page.getByRole("list", { name: "Students" }).getByText("Saman Kumara")).toBeVisible(
    NAVIGATION,
  );
});
