import { readFileSync } from "node:fs";

import { expect, test, type Page } from "@playwright/test";

/*
 * REAL BACKEND browser test for AIT-023..025 (no request mocking): Laravel,
 * the isolated test database and private file storage. Marking schemes are
 * created MANUALLY; no external AI service is called (the backend runs with
 * the fake AI provider). Documents are synthetic. Opt-in through
 * E2E_REAL_BACKEND_STATE; records are removed by the provisioning cleanup.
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
  student: Account;
  alpha: { slug: string; name: string };
}

const statePath = process.env.E2E_REAL_BACKEND_STATE;
const LONG = { timeout: 60_000 };
const BACKEND_URL = process.env.E2E_REAL_BACKEND_URL ?? "http://localhost:8000";

test.skip(!statePath, "Set E2E_REAL_BACKEND_STATE to run real backend integration tests.");
test.describe.configure({ mode: "serial" });

function loadState(): RealState {
  return JSON.parse(readFileSync(statePath ?? "", "utf-8")) as RealState;
}

/** A minimal valid PDF with correct cross-reference offsets. */
function pdf(pages: number): Buffer {
  const objects: string[] = ["<< /Type /Catalog /Pages 2 0 R >>"];
  const kids = Array.from({ length: pages }, (_, i) => `${3 + i} 0 R`).join(" ");
  objects.push(`<< /Type /Pages /Kids [${kids}] /Count ${pages} >>`);
  for (let i = 0; i < pages; i++)
    objects.push("<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>");

  let body = "%PDF-1.4\n";
  const offsets: number[] = [];
  objects.forEach((object, index) => {
    offsets.push(body.length);
    body += `${index + 1} 0 obj\n${object}\nendobj\n`;
  });
  const xref = body.length;
  body += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`;
  offsets.forEach((offset) => (body += `${String(offset).padStart(10, "0")} 00000 n \n`));
  body += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`;

  return Buffer.from(body, "latin1");
}

async function signIn(page: Page, email: string, password: string) {
  await page.goto("/login");
  await expect(page.getByLabel("Email address")).toBeEditable();
  await page.getByLabel("Email address").fill(email);
  await page.getByLabel("Password", { exact: true }).fill(password);
  await page.getByRole("button", { name: "Sign in", exact: true }).click();
  await expect(page).not.toHaveURL(/\/login/, LONG);
}

async function signOut(page: Page) {
  await page.getByRole("button", { name: /Account menu for/ }).click();
  await page.getByRole("menuitem", { name: "Log out" }).click();
  await expect(page).toHaveURL("/login?reason=signed_out", LONG);
}

interface ApiBody {
  data?: {
    public_id?: string;
    membership_public_id?: string;
    current_version?: { files: { purpose: string; public_id: string }[] };
  };
}

/** Authenticated API call from the page (session cookie + CSRF header). */
async function api(
  page: Page,
  method: string,
  path: string,
  body?: unknown,
): Promise<{ status: number; json: ApiBody | null }> {
  return page.evaluate(
    async ({ base, method: verb, path: target, body: payload }) => {
      const token = decodeURIComponent(
        document.cookie
          .split("; ")
          .find((c) => c.startsWith("XSRF-TOKEN="))
          ?.split("=")[1] ?? "",
      );
      const response = await fetch(`${base}/api/v1${target}`, {
        method: verb,
        credentials: "include",
        headers: {
          Accept: "application/json",
          "Content-Type": "application/json",
          "X-XSRF-TOKEN": token,
        },
        body: payload === undefined ? undefined : JSON.stringify(payload),
      });
      return { status: response.status, json: await response.json().catch(() => null) };
    },
    { base: BACKEND_URL, method, path, body },
  );
}

test("tutor workflow: examination, files, manual marking scheme, approval and privacy", async ({
  page,
}) => {
  test.setTimeout(420_000);
  const state = loadState();
  test.skip(!state.tutor, "The provisioning state has no tutor account.");
  const slug = state.alpha.slug;
  const code = `X${state.run}`.toUpperCase();

  // 1. Owner (who also holds the tutor role) signs in and prepares a class.
  await signIn(page, state.multi.email, state.multi.password);
  await page.goto(`/t/${slug}/owner/examinations`);
  await expect(page.getByRole("heading", { name: "Examinations", exact: true })).toBeVisible(LONG);
  const me = await api(page, "GET", `/tenants/${slug}/auth/context`);
  const subject = await api(page, "POST", `/tenants/${slug}/subjects`, {
    code,
    name: `Science ${state.run}`,
  });
  expect(subject.status).toBe(201);
  const klass = await api(page, "POST", `/tenants/${slug}/classes`, {
    subject_id: subject.json?.data?.public_id,
    code: `${code}-C`,
    name: `Exam class ${state.run}`,
    academic_year: 2027,
    tutor_membership_id: me.json?.data?.membership_public_id,
  });
  expect(klass.status).toBe(201);

  // 2. Create the examination.
  await page.reload();
  await page.getByRole("button", { name: "New examination" }).click(LONG);
  const dialog = page.getByRole("dialog");
  await expect(
    dialog.getByRole("option", { name: new RegExp(`Exam class ${state.run}`) }),
  ).toBeAttached(LONG);
  await dialog.getByLabel("Class").selectOption({ label: `Exam class ${state.run} (${code}-C)` });
  await dialog.getByLabel("Title").fill(`පරීක්ෂණය ${state.run}`);
  await dialog.getByLabel("Maximum marks").fill("4");
  await dialog.getByRole("button", { name: "Create examination" }).click();
  await expect(page.getByRole("heading", { name: `පරීක්ෂණය ${state.run}` })).toBeVisible(LONG);
  const examUrl = page.url();
  const examId = examUrl.split("/").pop() ?? "";

  // 3. Questions and marks.
  await page.getByRole("button", { name: "Add question" }).click();
  await page.getByRole("button", { name: "Add question" }).click();
  await page.getByLabel("Marks", { exact: true }).nth(0).fill("2");
  await page.getByLabel("Marks", { exact: true }).nth(1).fill("2");
  await page.getByRole("button", { name: "Save questions" }).click();
  await expect(page.getByText("Questions saved.")).toBeVisible(LONG);

  // 4 and 5. Upload the question paper and the model answer (synthetic PDFs).
  const fileInput = page.locator('input[type="file"]');
  await page.getByLabel("File type").selectOption("question_paper");
  await fileInput.setInputFiles({
    name: "question-paper.pdf",
    mimeType: "application/pdf",
    buffer: pdf(2),
  });
  await expect(page.getByText("question-paper.pdf")).toBeVisible(LONG);
  await page.getByLabel("File type").selectOption("model_answer");
  await fileInput.setInputFiles({
    name: "model-answer.pdf",
    mimeType: "application/pdf",
    buffer: pdf(1),
  });
  await expect(page.getByText("model-answer.pdf")).toBeVisible(LONG);

  // Files are inspected (isolated process) and scanned by the queue worker in
  // the background; the page polls until both are checked.
  await expect(page.getByText("Checked", { exact: true })).toHaveCount(2, { timeout: 90_000 });

  // A damaged PDF passes the cheap upload checks but the isolated inspector
  // rejects it; its bytes are deleted and the reason is shown.
  await fileInput.setInputFiles({
    name: "damaged.pdf",
    mimeType: "application/pdf",
    buffer: Buffer.from("%PDF-1.4\n1 0 obj\n<< /Type /Catalog", "latin1"),
  });
  const damaged = page.getByRole("listitem").filter({ hasText: "damaged.pdf" });
  await expect(damaged.getByText("Rejected", { exact: true })).toBeVisible({ timeout: 90_000 });
  await expect(damaged.getByText("The file is damaged or could not be read.")).toBeVisible();
  await expect(damaged.getByRole("button", { name: "Preview" })).toHaveCount(0);
  await damaged.getByRole("button", { name: "Remove damaged.pdf" }).click();
  await page.getByRole("dialog").getByRole("button", { name: "Remove file" }).click();
  await expect(page.getByText("damaged.pdf")).toHaveCount(0, LONG);

  // A spoofed file is rejected by the server.
  await fileInput.setInputFiles({
    name: "fake.pdf",
    mimeType: "application/pdf",
    buffer: Buffer.from("MZ not a pdf"),
  });
  await expect(page.getByText(/The file was rejected/)).toBeVisible(LONG);

  // AI-assisted extraction through the queue worker with the TEST provider
  // (not Gemini): it never invents answers, so the draft is empty and labelled.
  await page.getByRole("button", { name: "Suggest with AI" }).click();
  await expect(page.getByText("AI suggestion ready for review")).toBeVisible({ timeout: 90_000 });
  await expect(page.getByText("Test provider (not real AI)").first()).toBeVisible();
  await page.getByRole("link", { name: /Marking scheme v1/ }).click();
  await expect(page.getByText("Test provider output")).toBeVisible(LONG);

  // 6 and 7. The tutor enters the marking scheme (Sinhala alternative, partial marks).
  await expect(page.getByText("Question 1 has no model answer.")).toBeVisible(LONG);
  await page.getByLabel("Model answer").fill("පරිසර හිතකාමී");
  await page.getByRole("button", { name: "Add alternative" }).click();
  await page.getByLabel("Accepted alternative answers 1").fill("සොබාදහමට හිතකර");
  await page.getByRole("button", { name: /Question 2/ }).click();
  await page.getByLabel("Model answer").fill("ජලය සහ කාබන් ඩයොක්සයිඩ්");
  await page.getByLabel("Allowed marks").fill("0, 1, 2");
  await page.getByRole("button", { name: "Add criterion" }).click();
  await page.getByLabel("Criterion description").fill("Names water");
  await page.getByRole("button", { name: "Add criterion" }).click();
  await page.getByLabel("Criterion description").nth(1).fill("Names carbon dioxide");
  await page.getByRole("button", { name: "Save draft" }).click();
  await expect(
    page.getByText("Complete: every question has a model answer and consistent marks."),
  ).toBeVisible(LONG);
  const schemeUrl = page.url();
  const schemeId = schemeUrl.split("/").pop() ?? "";

  // 8. Review and approve.
  await page.getByRole("button", { name: "Approve" }).click();
  await page.getByRole("dialog").getByRole("button", { name: "Approve" }).click();
  await expect(page.getByText("Approved marking scheme", { exact: true })).toBeVisible(LONG);
  await expect(page.getByLabel("Model answer")).toBeDisabled();

  // 9. The approved version cannot be modified.
  const tamper = await api(
    page,
    "PUT",
    `/tenants/${slug}/exams/${examId}/marking-schemes/${schemeId}`,
    { lock_version: 99, answers: [] },
  );
  expect(tamper.status).toBe(409);
  const questionsLocked = await api(page, "PUT", `/tenants/${slug}/exams/${examId}/questions`, {
    questions: [{ question_code: "1", maximum_marks: "4" }],
  });
  expect(questionsLocked.status).toBe(409);
  const exam = await api(page, "GET", `/tenants/${slug}/exams/${examId}`);
  const modelAnswer = exam.json?.data?.current_version?.files.find(
    (file) => file.purpose === "model_answer",
  );
  const fileUrl = `/tenants/${slug}/exams/${examId}/files/${modelAnswer?.public_id ?? ""}`;
  expect((await api(page, "GET", fileUrl)).status).toBe(200);
  await signOut(page);

  // 10. An unassigned tutor and a student cannot retrieve the model answer.
  await signIn(page, state.tutor!.email, state.tutor!.password);
  expect((await api(page, "GET", fileUrl)).status).toBe(404);
  expect(
    (await api(page, "GET", `/tenants/${slug}/exams/${examId}/marking-schemes/${schemeId}`)).status,
  ).toBe(404);
  await signOut(page);

  await signIn(page, state.student.email, state.student.password);
  expect((await api(page, "GET", fileUrl)).status).toBe(403);
  expect((await api(page, "GET", `/tenants/${slug}/exams/${examId}`)).status).toBe(403);
});
