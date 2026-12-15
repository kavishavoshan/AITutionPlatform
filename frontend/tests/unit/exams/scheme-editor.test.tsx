import { act, renderHook, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClientProvider } from "@tanstack/react-query";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { ExamDetailPage } from "@/features/exams/components/exam-detail-page";
import { MarkingSchemeEditorPage } from "@/features/exams/components/marking-scheme-editor-page";
import { academicKey } from "@/hooks/academics/use-academics";
import { useSaveScheme } from "@/hooks/exams/use-exams";
import { ApiError } from "@/lib/api/api-error";
import * as examsService from "@/services/tenant/exams-service";
import type { SchemeDetail } from "@/types/exams";

import { TENANT_A, TENANT_B, makeContext, makeUser } from "../../helpers/auth-fixtures";
import { EXAM_ID, Q1, SCHEME_ID, makeExam, makeScheme } from "../../helpers/exam-fixtures";
import { resetNavigation, setLocation } from "../../helpers/navigation-mock";
import { createTestQueryClient, renderWithProviders, resetTestLocale } from "../../helpers/render";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/tenant/exams-service");
vi.mock("sonner", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

const exams = vi.mocked(examsService);

function render(
  ui: React.ReactElement,
  roles: Parameters<typeof makeContext>[0] = ["tenant_owner"],
) {
  return renderWithProviders(
    <ActiveTenantProvider context={makeContext(roles)}>{ui}</ActiveTenantProvider>,
    createTestQueryClient({ status: "authenticated", user: makeUser() }),
  );
}

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
  setLocation(`/t/alpha-tuition/owner/examinations/${EXAM_ID}/marking-schemes/${SCHEME_ID}`, "", {
    workspace: "owner",
    examId: EXAM_ID,
    schemeId: SCHEME_ID,
  });
});

describe("Marking scheme editor", () => {
  it("distinguishes AI suggestions and lists validation issues", async () => {
    exams.getScheme.mockResolvedValue(makeScheme());

    render(<MarkingSchemeEditorPage />);

    expect(await screen.findByText("AI suggestion, not yet reviewed")).toBeInTheDocument();
    expect(screen.getByText("Handwriting unclear")).toBeInTheDocument();
    expect(screen.getByDisplayValue("පරිසර හිතකාමී")).toBeInTheDocument();
    expect(screen.getByDisplayValue("සොබාදහමට හිතකර")).toBeInTheDocument();
    expect(
      within(screen.getByRole("list", { name: "Validation" })).getByText(
        "Question 2 has no model answer.",
      ),
    ).toBeInTheDocument();
    // Approval is unavailable while issues remain.
    expect(screen.getByRole("button", { name: "Approve" })).toBeDisabled();
  });

  it("saves edits with the loaded lock version", async () => {
    const user = userEvent.setup();
    exams.getScheme.mockResolvedValue(makeScheme());
    exams.saveScheme.mockResolvedValue(makeScheme({ lock_version: 4 }));

    render(<MarkingSchemeEditorPage />);
    await user.click(await screen.findByRole("button", { name: "Add alternative" }));
    await user.type(screen.getByLabelText("Accepted alternative answers 2"), "පරිසරයට හිතකර");
    await user.click(screen.getByRole("button", { name: /Question 2/ }));
    await user.type(screen.getByLabelText("Model answer"), "ජලය සහ කාබන් ඩයොක්සයිඩ්");
    const marks = screen.getByLabelText("Allowed marks");
    await user.clear(marks);
    await user.type(marks, "0, 1, 2");
    await user.click(screen.getByRole("button", { name: "Save draft" }));

    await waitFor(() => expect(exams.saveScheme).toHaveBeenCalled());
    const [, , , lockVersion, answers] = exams.saveScheme.mock.calls[0]!;
    expect(lockVersion).toBe(3);
    expect(answers[0]!.accepted_alternatives).toEqual(["සොබාදහමට හිතකර", "පරිසරයට හිතකර"]);
    expect(answers[1]!).toMatchObject({
      canonical_answer: "ජලය සහ කාබන් ඩයොක්සයිඩ්",
      allowed_marks: ["0", "1", "2"],
    });
  });

  it("explains a concurrent-edit conflict without losing the page", async () => {
    const user = userEvent.setup();
    exams.getScheme.mockResolvedValue(makeScheme());
    exams.saveScheme.mockRejectedValue(
      new ApiError("Stale", { code: "STALE_SCHEME", status: 409 }),
    );

    render(<MarkingSchemeEditorPage />);
    await user.type(await screen.findByLabelText("Model answer"), " ");
    await user.click(screen.getByRole("button", { name: "Save draft" }));

    expect(
      await screen.findByText(/Someone else saved this marking scheme first/),
    ).toBeInTheDocument();
  });

  it("keeps each question's allowed marks separate when switching", async () => {
    const user = userEvent.setup();
    exams.getScheme.mockResolvedValue(makeScheme());

    render(<MarkingSchemeEditorPage />);
    expect(await screen.findByLabelText("Allowed marks")).toHaveValue("0, 2");
    await user.click(screen.getByRole("button", { name: /Question 2/ }));
    await user.clear(screen.getByLabelText("Allowed marks"));
    await user.type(screen.getByLabelText("Allowed marks"), "0, 0.5, 1, 2");
    await user.click(screen.getByRole("button", { name: /Question 1/ }));

    expect(screen.getByLabelText("Allowed marks")).toHaveValue("0, 2");
  });

  it("flags invalid allowed marks", async () => {
    const user = userEvent.setup();
    exams.getScheme.mockResolvedValue(makeScheme());

    render(<MarkingSchemeEditorPage />);
    const marks = await screen.findByLabelText("Allowed marks");
    await user.clear(marks);
    await user.type(marks, "0, 1.2345");

    expect(marks).toHaveAttribute("aria-invalid", "true");
  });

  it("approves a complete scheme after confirmation", async () => {
    const user = userEvent.setup();
    const complete = makeScheme({ issues: [] });
    exams.getScheme.mockResolvedValue(complete);
    exams.approveScheme.mockResolvedValue({
      ...complete,
      status: "approved",
      editable: false,
      content_hash: "f".repeat(64),
    });

    render(<MarkingSchemeEditorPage />);
    await user.click(await screen.findByRole("button", { name: "Approve" }));
    const dialog = await screen.findByRole("dialog");
    expect(
      within(dialog).getByText(
        "Approved schemes cannot be changed. Marks will follow exactly this version.",
      ),
    ).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: "Approve" }));

    await waitFor(() =>
      expect(exams.approveScheme).toHaveBeenCalledWith("alpha-tuition", EXAM_ID, SCHEME_ID, 3),
    );
  });

  it("shows approved schemes read-only", async () => {
    exams.getScheme.mockResolvedValue(
      makeScheme({ status: "approved", editable: false, issues: [], content_hash: "b".repeat(64) }),
    );

    render(<MarkingSchemeEditorPage />);

    expect(await screen.findByText("Approved marking scheme")).toBeInTheDocument();
    expect(screen.getByLabelText("Model answer")).toBeDisabled();
    expect(screen.queryByRole("button", { name: "Save draft" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Approve" })).not.toBeInTheDocument();
  });

  it("does not offer approval to users without the approve permission", async () => {
    exams.getScheme.mockResolvedValue(makeScheme({ issues: [] }));
    const context = makeContext(["tutor"]);

    renderWithProviders(
      <ActiveTenantProvider
        context={{
          ...context,
          permissions: context.permissions.filter((p) => p !== "marking_schemes.approve"),
        }}
      >
        <MarkingSchemeEditorPage />
      </ActiveTenantProvider>,
      createTestQueryClient({ status: "authenticated", user: makeUser() }),
    );

    expect(await screen.findByRole("button", { name: "Save draft" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Approve" })).not.toBeInTheDocument();
  });
});

describe("AI extraction controls", () => {
  it("requests an extraction and shows its review notes", async () => {
    const user = userEvent.setup();
    setLocation(`/t/alpha-tuition/owner/examinations/${EXAM_ID}`, "", {
      workspace: "owner",
      examId: EXAM_ID,
    });
    exams.getExam.mockResolvedValue(makeExam());
    exams.listSchemes.mockResolvedValue([]);
    exams.listExtractions.mockResolvedValue([
      {
        public_id: "01KCEXTRACT000000000000001",
        status: "succeeded",
        exam_version: "01KCVERS10N000000000000001",
        marking_scheme: SCHEME_ID,
        provider: "fake",
        is_test_provider: true,
        model: "gemini-3.5-flash-lite",
        model_version: null,
        prompt_version: "rubric-extraction-v1",
        credential_source: "none",
        attempt_count: 1,
        max_attempts: 3,
        failure_code: null,
        flags: [
          {
            question_code: "2",
            code: "MISSING_QUESTION",
            message: "Question 2 was not found in the model answer documents.",
          },
        ],
        suggested_questions: 1,
        usage: { input_tokens: 100, output_tokens: 50, total_tokens: 150, duration_ms: 1 },
        requested_at: null,
        finished_at: null,
      },
    ]);
    exams.requestExtraction.mockRejectedValue(
      new ApiError("Limit", { code: "AI_LIMIT_REACHED", status: 429 }),
    );

    render(<ExamDetailPage />);

    expect(await screen.findByText("AI suggestion ready for review")).toBeInTheDocument();
    expect(
      screen.getByText("Question 2 was not found in the model answer documents."),
    ).toBeInTheDocument();
    expect(screen.getByText(/AI suggestions can be wrong/)).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "Suggest with AI" }));
    expect(
      await screen.findByText(/The AI limit for your tuition business has been reached/),
    ).toBeInTheDocument();
  });
});

describe("Scheme mutation isolation", () => {
  it("saves to, and caches under, the tenant and user the edit started in", async () => {
    let resolve: (value: SchemeDetail) => void = () => undefined;
    exams.saveScheme.mockReturnValue(new Promise((r) => (resolve = r)));
    const client = createTestQueryClient({ status: "authenticated", user: makeUser() });
    let context = makeContext(["tenant_owner"], TENANT_A);
    const wrapper = ({ children }: { children: ReactNode }) => (
      <QueryClientProvider client={client}>
        <ActiveTenantProvider context={context}>{children}</ActiveTenantProvider>
      </QueryClientProvider>
    );
    const { result, rerender } = renderHook(() => useSaveScheme(EXAM_ID, SCHEME_ID), { wrapper });

    act(() =>
      result.current.mutate({
        lockVersion: 3,
        answers: [
          {
            question_id: Q1,
            canonical_answer: "x",
            accepted_alternatives: [],
            allowed_marks: ["0", "2"],
            required_concepts: [],
            semantic_instructions: "",
            incorrect_guidance: "",
            explanation: "",
            tutor_notes: "",
            criteria: [],
          },
        ],
      }),
    );
    context = makeContext(["tenant_owner"], TENANT_B);
    rerender();
    await act(async () => resolve(makeScheme({ lock_version: 4 })));

    expect(exams.saveScheme).toHaveBeenCalledWith(
      "alpha-tuition",
      EXAM_ID,
      SCHEME_ID,
      3,
      expect.anything(),
    );
    const user = makeUser().public_id;
    expect(
      client.getQueryData(
        academicKey(
          { publicId: TENANT_B.public_id, userId: user },
          "marking-schemes",
          "detail",
          `${EXAM_ID}:${SCHEME_ID}`,
        ),
      ),
    ).toBeUndefined();
    expect(
      client.getQueryData<SchemeDetail>(
        academicKey(
          { publicId: TENANT_A.public_id, userId: user },
          "marking-schemes",
          "detail",
          `${EXAM_ID}:${SCHEME_ID}`,
        ),
      )?.lock_version,
    ).toBe(4);
  });
});
