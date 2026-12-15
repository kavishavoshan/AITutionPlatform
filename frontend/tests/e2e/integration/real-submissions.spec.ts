import { readFileSync } from "node:fs";

import { expect, test, type Page } from "@playwright/test";

/*
 * REAL BACKEND browser test for AIT-026/027 (no request mocking): Laravel,
 * the isolated test database, private file storage and a queue worker for
 * background inspection. Documents are synthetic; no external AI service is
 * called and nothing is marked. Opt-in through E2E_REAL_BACKEND_STATE;
 * records are removed by the provisioning cleanup.
 */

interface Account {
  email: string;
  password: string;
  name: string;
}

interface RealState {
  run: string;
  multi: Account;
  tutor: Account;
  student: Account;
  student2?: Account;
  admin: Account;
  alpha: { slug: string };
  beta: { slug: string };
}

type Json = { [key: string]: unknown };

const statePath = process.env.E2E_REAL_BACKEND_STATE;
const LONG = { timeout: 60_000 };
const INSPECTION = { timeout: 120_000 };
const BACKEND_URL = process.env.E2E_REAL_BACKEND_URL ?? "http://localhost:8000";

test.skip(!statePath, "Set E2E_REAL_BACKEND_STATE to run real backend integration tests.");
test.describe.configure({ mode: "serial" });

function loadState(): RealState {
  return JSON.parse(readFileSync(statePath ?? "", "utf-8")) as RealState;
}

/** Reads a dotted path ("data.files.0.public_id") from a JSON value. */
function dig(value: unknown, path: string): unknown {
  return path.split(".").reduce<unknown>((current, key) => {
    if (current === null || typeof current !== "object") return undefined;
    return (current as Json)[key];
  }, value);
}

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

/** A 2x2 PNG standing in for a photographed handwritten Sinhala page (synthetic). */
const PAGE_PNG = Buffer.from(
  "iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGP8z8DAwMDAxMDAwMDAAAANHQEDasKb6QAAAABJRU5ErkJggg==",
  "base64",
);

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

/** Authenticated API call from the page (session cookie + CSRF header). */
async function api(
  page: Page,
  method: string,
  path: string,
  body?: unknown,
): Promise<{ status: number; json: unknown }> {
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

function localTime(date: Date, timeZone: string): string {
  const parts = Object.fromEntries(
    new Intl.DateTimeFormat("en-CA", {
      timeZone,
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
      hour: "2-digit",
      minute: "2-digit",
      hourCycle: "h23",
    })
      .formatToParts(date)
      .map((part) => [part.type, part.value]),
  );
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

test("published examination: student submission, idempotency, staff view and isolation", async ({
  page,
}) => {
  test.setTimeout(600_000);
  const state = loadState();
  test.skip(!state.student2, "The provisioning state has no second student.");
  const slug = state.alpha.slug;
  const code = `S${state.run}`.toUpperCase();

  // 1. Owner (also a tutor) prepares a class with both students and creates the examination.
  await signIn(page, state.multi.email, state.multi.password);
  await page.goto(`/t/${slug}/owner/examinations`);
  await expect(page.getByRole("heading", { name: "Examinations", exact: true })).toBeVisible(LONG);
  const me = await api(page, "GET", `/tenants/${slug}/auth/context`);
  const subject = await api(page, "POST", `/tenants/${slug}/subjects`, {
    code,
    name: `Science ${state.run}`,
  });
  const klass = await api(page, "POST", `/tenants/${slug}/classes`, {
    subject_id: dig(subject.json, "data.public_id"),
    code: `${code}-C`,
    name: `Submission class ${state.run}`,
    academic_year: 2027,
    tutor_membership_id: dig(me.json, "data.membership_public_id"),
  });
  expect(klass.status).toBe(201);
  const classId = String(dig(klass.json, "data.public_id"));
  const students = await api(page, "GET", `/tenants/${slug}/students?search=E2E-S`);
  const studentIds = (dig(students.json, "data") as Json[]).map((row) =>
    String(dig(row, "public_id")),
  );
  expect(studentIds).toHaveLength(2);
  expect(
    (
      await api(page, "POST", `/tenants/${slug}/classes/${classId}/students`, {
        student_ids: studentIds,
      })
    ).status,
  ).toBe(200);

  const created = await api(page, "POST", `/tenants/${slug}/exams`, {
    class_id: classId,
    title: `පරීක්ෂණය ${state.run}`,
    maximum_marks: "4",
  });
  expect(created.status).toBe(201);
  const examId = String(dig(created.json, "data.public_id"));
  const withQuestions = await api(page, "PUT", `/tenants/${slug}/exams/${examId}/questions`, {
    questions: [
      { question_code: "1", maximum_marks: "2" },
      { question_code: "2", maximum_marks: "2" },
    ],
  });
  const questions = dig(withQuestions.json, "data.current_version.questions") as Json[];

  // 2 and 3. Owner uploads the question paper and model answer; background inspection completes.
  await page.goto(`/t/${slug}/owner/examinations/${examId}`);
  const fileInput = page.locator('input[type="file"]');
  await page.getByLabel("File type").selectOption("question_paper");
  await fileInput.setInputFiles({
    name: "question-paper.pdf",
    mimeType: "application/pdf",
    buffer: pdf(1),
  });
  await expect(page.getByText("question-paper.pdf")).toBeVisible(LONG);
  await page.getByLabel("File type").selectOption("model_answer");
  await fileInput.setInputFiles({
    name: "model-answer.pdf",
    mimeType: "application/pdf",
    buffer: pdf(1),
  });
  await expect(page.getByText("Checked", { exact: true })).toHaveCount(2, INSPECTION);

  // 4. Marking scheme created and approved.
  const scheme = await api(page, "POST", `/tenants/${slug}/exams/${examId}/marking-schemes`);
  const schemeId = String(dig(scheme.json, "data.public_id"));
  const saved = await api(
    page,
    "PUT",
    `/tenants/${slug}/exams/${examId}/marking-schemes/${schemeId}`,
    {
      lock_version: dig(scheme.json, "data.lock_version"),
      answers: questions.map((question) => ({
        question_id: dig(question, "public_id"),
        canonical_answer: "පරිසර හිතකාමී",
        allowed_marks: ["0", "1", "2"],
      })),
    },
  );
  expect(saved.status).toBe(200);
  const approved = await api(
    page,
    "POST",
    `/tenants/${slug}/exams/${examId}/marking-schemes/${schemeId}/approve`,
    {
      lock_version: dig(saved.json, "data.lock_version"),
    },
  );
  expect(approved.status).toBe(200);

  // 5. Schedule (tenant time), mark ready and publish.
  const detail = await api(page, "GET", `/tenants/${slug}/exams/${examId}`);
  const zone = String(dig(detail.json, "data.timezone"));
  const now = Date.now();
  expect(
    (
      await api(page, "PATCH", `/tenants/${slug}/exams/${examId}`, {
        opens_at_local: localTime(new Date(now - 60 * 60_000), zone),
        closes_at_local: localTime(new Date(now + 24 * 60 * 60_000), zone),
      })
    ).status,
  ).toBe(200);
  expect((await api(page, "POST", `/tenants/${slug}/exams/${examId}/mark-ready`)).status).toBe(200);
  expect((await api(page, "POST", `/tenants/${slug}/exams/${examId}/publish`)).status).toBe(200);
  await signOut(page);

  // 6 and 7. The enrolled student signs in and opens the examination.
  await signIn(page, state.student.email, state.student.password);
  await page.goto(`/t/${slug}/student/examinations`);
  await expect(page.getByRole("heading", { name: "My examinations" })).toBeVisible(LONG);
  await page.getByRole("link", { name: new RegExp(`පරීක්ෂණය ${state.run}`) }).click();
  await expect(page.getByRole("heading", { name: `පරීක්ෂණය ${state.run}` })).toBeVisible(LONG);
  await expect(page.getByText("model-answer.pdf")).toHaveCount(0);

  // 8. Question paper download (private, authorized).
  const download = page.waitForEvent("download");
  await page.getByRole("button", { name: "Download question-paper.pdf" }).click();
  expect((await download).suggestedFilename()).toBe("question-paper.pdf");

  // 9 and 10. Upload a synthetic answer page; background inspection completes.
  await page.getByRole("button", { name: "Start answer submission" }).click();
  await expect(page.getByText("Add your answer pages")).toBeVisible(LONG);
  const submissionUrl = page.url();
  const submissionId = submissionUrl.split("/").pop() ?? "";
  await page.locator('input[type="file"][multiple]').setInputFiles({
    name: "answer-page-1.png",
    mimeType: "image/png",
    buffer: PAGE_PNG,
  });
  await expect(page.getByText("Ready to submit")).toBeVisible(INSPECTION);

  // 11. Finalize after confirming the page order.
  const draft = await api(page, "GET", `/tenants/${slug}/my/submissions/${submissionId}`);
  await page.getByRole("button", { name: "Submit answers" }).click();
  await page.getByRole("dialog").getByRole("button", { name: "Submit answers" }).click();
  await expect(page.getByText(/Answers submitted/)).toBeVisible(LONG);

  // 12. A duplicate finalization returns the same submission, unchanged.
  const duplicate = await api(
    page,
    "POST",
    `/tenants/${slug}/my/submissions/${submissionId}/finalize`,
    {
      lock_version: dig(draft.json, "data.lock_version"),
      confirm: true,
    },
  );
  expect(duplicate.status).toBe(200);
  expect(dig(duplicate.json, "data.already_submitted")).toBe(true);
  expect(dig(duplicate.json, "data.public_id")).toBe(submissionId);
  const fileId = String(dig(duplicate.json, "data.files.0.public_id"));
  const ownFile = `/tenants/${slug}/my/submissions/${submissionId}/files/${fileId}`;
  await signOut(page);

  // 13. The assigned tutor (the owner holds the tutor role) views the submission.
  await signIn(page, state.multi.email, state.multi.password);
  await page.goto(`/t/${slug}/tutor/examinations/${examId}/submissions`);
  await expect(
    page.getByText(state.student.name, { exact: true }).filter({ visible: true }),
  ).toBeVisible(LONG);
  await page.getByRole("link", { name: "View", exact: true }).filter({ visible: true }).click();
  await expect(page.getByText("answer-page-1.png")).toBeVisible(LONG);
  const staffFile = `/tenants/${slug}/exams/${examId}/submissions/${submissionId}/files/${fileId}`;
  expect((await api(page, "GET", staffFile)).status).toBe(200);

  // 15 (part). The owner's student membership in another tenant cannot reach it.
  expect(
    (await api(page, "GET", `/tenants/${state.beta.slug}/my/submissions/${submissionId}`)).status,
  ).toBe(404);
  expect(
    (
      await api(
        page,
        "GET",
        `/tenants/${state.beta.slug}/exams/${examId}/submissions/${submissionId}`,
      )
    ).status,
  ).toBe(403);
  await signOut(page);

  // An unassigned tutor cannot see it.
  await signIn(page, state.tutor.email, state.tutor.password);
  expect((await api(page, "GET", staffFile)).status).toBe(404);
  await signOut(page);

  // 14. Another student cannot access the submission or its files.
  await signIn(page, state.student2!.email, state.student2!.password);
  expect((await api(page, "GET", `/tenants/${slug}/my/submissions/${submissionId}`)).status).toBe(
    404,
  );
  expect((await api(page, "GET", ownFile)).status).toBe(404);
  expect((await api(page, "GET", staffFile)).status).toBe(403);
  await signOut(page);

  // 15. A platform administrator (no tenant membership) has no access either.
  await signIn(page, state.admin.email, state.admin.password);
  expect((await api(page, "GET", ownFile)).status).toBe(404);
  expect((await api(page, "GET", staffFile)).status).toBe(404);
});
