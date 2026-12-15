import { expect, test } from "@playwright/test";

import { MockBackend, USERS } from "./support/mock-backend";
import { installExamMock } from "./support/mock-exams";
import { installSubmissionMock } from "./support/mock-submissions";
import { installTenantAdminMock } from "./support/mock-tenant-admin";

/*
 * MOCKED browser tests for AIT-023..025 examination screens. The Laravel
 * backend is simulated; rules are proven by backend feature tests and
 * tests/e2e/integration/real-exams.spec.ts.
 */

// Detail routes compile on first visit in the dev server.
const NAVIGATION = { timeout: 90_000 };

test.describe.configure({ timeout: 240_000 });

let backend: MockBackend;

test.beforeEach(async ({ context }) => {
  backend = new MockBackend(context);
  installTenantAdminMock(backend);
  installExamMock(backend);
  installSubmissionMock(backend);
  await backend.install();
});

test("owner creates an examination, sets questions and approves a marking scheme", async ({
  page,
}) => {
  await backend.signInAs(USERS.multi);
  await page.goto("/t/alpha-tuition/owner/examinations");

  await page.getByRole("button", { name: "New examination" }).click(NAVIGATION);
  let dialog = page.getByRole("dialog");
  await expect(dialog.getByRole("option", { name: /Grade 10 Science/ })).toBeAttached(NAVIGATION);
  await dialog.getByLabel("Class").selectOption({ label: "Grade 10 Science (G10)" });
  await dialog.getByLabel("Title").fill("Science term test");
  await dialog.getByLabel("Maximum marks").fill("4");
  await dialog.getByRole("button", { name: "Create examination" }).click();

  await expect(page.getByRole("heading", { name: "Science term test" })).toBeVisible(NAVIGATION);
  await page.getByRole("button", { name: "Add question" }).click();
  await page.getByRole("button", { name: "Add question" }).click();
  const marks = page.getByLabel("Marks", { exact: true });
  await marks.nth(0).fill("2.5");
  await marks.nth(1).fill("1.5");
  await expect(page.getByText("Questions total 4 of 4 marks.")).toBeVisible();
  await page.getByRole("button", { name: "Save questions" }).click();
  await expect(page.getByText("Questions saved.")).toBeVisible();

  await page.getByRole("button", { name: "New draft" }).click();
  await expect(page.getByText("Question 1 has no model answer.")).toBeVisible(NAVIGATION);
  await page.getByLabel("Model answer").fill("පරිසර හිතකාමී");
  await page.getByRole("button", { name: "Add alternative" }).click();
  await page.getByLabel("Accepted alternative answers 1").fill("සොබාදහමට හිතකර");
  await page.getByRole("button", { name: /Question 2/ }).click();
  await page.getByLabel("Model answer").fill("ජලය");
  await page.getByRole("button", { name: "Save draft" }).click();
  await expect(
    page.getByText("Complete: every question has a model answer and consistent marks."),
  ).toBeVisible();

  await page.getByRole("button", { name: "Approve" }).click();
  dialog = page.getByRole("dialog");
  await dialog.getByRole("button", { name: "Approve" }).click();
  await expect(page.getByText("Approved marking scheme", { exact: true })).toBeVisible();
  await expect(page.getByLabel("Model answer")).toBeDisabled();
});

test("tutor without management sees no examination controls on a phone", async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await backend.signInAs(USERS.tutor);
  await page.goto("/t/alpha-tuition/tutor/examinations");

  await expect(page.getByRole("heading", { name: "Examinations", exact: true })).toBeVisible(
    NAVIGATION,
  );
  await expect(page.getByText("No examinations")).toBeVisible();
});

test("student opens an examination, uploads answer pages and submits", async ({ page }) => {
  await backend.signInAs(USERS.student);
  await page.goto("/t/alpha-tuition/student/examinations");

  await expect(page.getByRole("heading", { name: "My examinations" })).toBeVisible(NAVIGATION);
  await page.getByRole("link", { name: /Science term test/ }).click();
  await expect(page.getByRole("heading", { name: "Science term test" })).toBeVisible(NAVIGATION);
  await expect(page.getByText("පරිසරය")).toBeVisible();

  await page.getByRole("button", { name: "Start answer submission" }).click();
  await expect(page.getByText("Add your answer pages")).toBeVisible(NAVIGATION);

  await page.locator('input[type="file"][multiple]').setInputFiles({
    name: "page.jpg",
    mimeType: "image/jpeg",
    buffer: Buffer.from("synthetic answer page"),
  });
  // Pending first, then ready after the background check (polling).
  await expect(page.getByText("Ready to submit")).toBeVisible({ timeout: 20_000 });

  await page.getByRole("button", { name: "Submit answers" }).click();
  await page.getByRole("dialog").getByRole("button", { name: "Submit answers" }).click();
  await expect(page.getByText(/Answers submitted/)).toBeVisible();
  await expect(page.getByText("Reference: 01KCE2ESVBM1SS10N000000001")).toBeVisible();
});
