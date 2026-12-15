import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { ExamDetailPage } from "@/features/exams/components/exam-detail-page";
import { ExaminationsRoute } from "@/features/exams/components/exams-page";
import { ApiError } from "@/lib/api/api-error";
import * as csv from "@/lib/csv";
import * as academicService from "@/services/tenant/classes-service";
import * as examsService from "@/services/tenant/exams-service";
import type { TenantContext } from "@/types/auth";

import { makeClass } from "../../helpers/academic-fixtures";
import { makeContext, makeUser } from "../../helpers/auth-fixtures";
import { EXAM_ID, Q1, Q2, makeExam } from "../../helpers/exam-fixtures";
import { resetNavigation, setLocation } from "../../helpers/navigation-mock";
import {
  createTestQueryClient,
  renderWithProviders,
  resetTestLocale,
  setTestLocale,
} from "../../helpers/render";
import { pagination } from "../../helpers/tenant-admin-fixtures";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/tenant/exams-service");
vi.mock("@/services/tenant/classes-service");
vi.mock("@/lib/csv", async (original) => ({
  ...(await original<typeof import("@/lib/csv")>()),
  downloadFile: vi.fn(),
}));
vi.mock("sonner", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

const exams = vi.mocked(examsService);
const academic = vi.mocked(academicService);

function render(ui: React.ReactElement, context: TenantContext = makeContext(["tenant_owner"])) {
  return renderWithProviders(
    <ActiveTenantProvider context={context}>{ui}</ActiveTenantProvider>,
    createTestQueryClient({ status: "authenticated", user: makeUser() }),
  );
}

function detail(workspace = "owner") {
  setLocation(`/t/alpha-tuition/${workspace}/examinations/${EXAM_ID}`, "", {
    workspace,
    examId: EXAM_ID,
  });
}

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
  exams.listSchemes.mockResolvedValue([]);
  exams.listExtractions.mockResolvedValue([]);
  academic.listClasses.mockResolvedValue({
    classes: [makeClass({ name: "Grade 10 Science" })],
    pagination: pagination(1),
  });
});

describe("Examination list", () => {
  it("lists examinations and offers creation to managers", async () => {
    setLocation("/t/alpha-tuition/owner/examinations", "", { workspace: "owner" });
    exams.listExams.mockResolvedValue({ exams: [makeExam()], pagination: pagination(1) });

    render(<ExaminationsRoute />);

    const table = await screen.findByRole("table");
    expect(within(table).getByRole("link", { name: "Grade 10 Science Term Test" })).toHaveAttribute(
      "href",
      `/t/alpha-tuition/owner/examinations/${EXAM_ID}`,
    );
    expect(screen.getByRole("button", { name: "New examination" })).toBeInTheDocument();
  });

  it("gives students their own portal instead of the management list", () => {
    setLocation("/t/alpha-tuition/student/examinations", "", { workspace: "student" });

    render(<ExaminationsRoute />, makeContext(["student"]));

    expect(exams.listExams).not.toHaveBeenCalled();
    expect(screen.getByRole("heading", { name: "My examinations" })).toBeInTheDocument();
  });

  it("validates marks and schedule before creating", async () => {
    const user = userEvent.setup();
    setLocation("/t/alpha-tuition/owner/examinations", "", { workspace: "owner" });
    exams.listExams.mockResolvedValue({ exams: [], pagination: pagination(0) });
    exams.createExam.mockResolvedValue(makeExam());

    render(<ExaminationsRoute />);
    await user.click(await screen.findByRole("button", { name: "New examination" }));
    const dialog = await screen.findByRole("dialog");
    await screen.findByRole("option", { name: /Grade 10 Science/ });

    await user.selectOptions(
      within(dialog).getByLabelText("Class"),
      within(dialog).getByRole("option", { name: /Grade 10 Science/ }),
    );
    await user.type(within(dialog).getByLabelText("Title"), "Term test");
    await user.type(within(dialog).getByLabelText("Maximum marks"), "1.2345");
    await user.click(within(dialog).getByRole("button", { name: "Create examination" }));
    expect(
      await within(dialog).findByText(
        "Enter marks greater than 0 with up to three decimal places.",
      ),
    ).toBeInTheDocument();

    await user.clear(within(dialog).getByLabelText("Maximum marks"));
    await user.type(within(dialog).getByLabelText("Maximum marks"), "50");
    await user.type(within(dialog).getByLabelText("Opens"), "2027-02-01T10:00");
    await user.type(within(dialog).getByLabelText("Closes"), "2027-02-01T09:00");
    await user.click(within(dialog).getByRole("button", { name: "Create examination" }));
    expect(
      await within(dialog).findByText("The closing time must be after the opening time."),
    ).toBeInTheDocument();
    expect(exams.createExam).not.toHaveBeenCalled();
  });
});

describe("Examination detail", () => {
  it("shows readiness, files and lifecycle actions", async () => {
    detail();
    exams.getExam.mockResolvedValue(makeExam());

    render(<ExamDetailPage />);

    expect(
      await screen.findByRole("heading", { name: "Grade 10 Science Term Test" }),
    ).toBeInTheDocument();
    const readiness = screen.getByRole("list", { name: "Readiness" });
    expect(within(readiness).getByText("Questions added")).toBeInTheDocument();
    expect(
      within(readiness).getByText("Approve a complete marking scheme for this version."),
    ).toBeInTheDocument();
    expect(screen.getByText("model-answer.pdf")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Mark ready" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Publish" })).not.toBeInTheDocument();
  });

  it("confirms lifecycle transitions and explains refusals", async () => {
    const user = userEvent.setup();
    detail();
    exams.getExam.mockResolvedValue(makeExam());
    exams.transitionExam.mockRejectedValue(
      new ApiError("Not ready", { code: "EXAM_NOT_READY", status: 409 }),
    );

    render(<ExamDetailPage />);
    await user.click(await screen.findByRole("button", { name: "Mark ready" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText("Mark this examination ready?")).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: "Mark ready" }));

    await waitFor(() =>
      expect(exams.transitionExam).toHaveBeenCalledWith("alpha-tuition", EXAM_ID, "mark-ready"),
    );
    expect(
      await screen.findByText("The examination is not ready yet. Check the readiness list."),
    ).toBeInTheDocument();
  });

  it("edits questions with exact totals and preserved identities", async () => {
    const user = userEvent.setup();
    detail();
    exams.getExam.mockResolvedValue(makeExam());
    exams.saveQuestions.mockResolvedValue(makeExam());

    render(<ExamDetailPage />);
    expect(await screen.findByText("Questions total 4 of 4 marks.")).toBeInTheDocument();

    const marks = screen.getAllByLabelText("Marks");
    await user.clear(marks[1]!);
    await user.type(marks[1]!, "1.75");
    expect(await screen.findByText("Questions total 3.75 of 4 marks.")).toBeInTheDocument();

    // Duplicate codes are refused before saving.
    const codes = screen.getAllByLabelText("Code");
    await user.clear(codes[1]!);
    await user.type(codes[1]!, "1");
    await user.click(screen.getByRole("button", { name: "Save questions" }));
    expect(await screen.findByText("Each question code must be unique.")).toBeInTheDocument();
    expect(exams.saveQuestions).not.toHaveBeenCalled();

    await user.clear(codes[1]!);
    await user.type(codes[1]!, "2(a)");
    await user.click(screen.getAllByRole("button", { name: "Move up" })[1]!);
    await user.click(screen.getByRole("button", { name: "Save questions" }));

    await waitFor(() => expect(exams.saveQuestions).toHaveBeenCalled());
    const input = exams.saveQuestions.mock.calls[0]![2];
    expect(input.questions.map((q) => q.public_id)).toEqual([Q2, Q1]);
    expect(input.questions[0]).toMatchObject({ question_code: "2(a)", maximum_marks: "1.75" });
  });

  it("is read-only once the version is locked", async () => {
    detail();
    exams.getExam.mockResolvedValue(
      makeExam({ status: "ready" }, { editable: false, frozen_at: "2027-01-06T00:00:00+00:00" }),
    );

    render(<ExamDetailPage />);

    expect(
      await screen.findByText("This version is locked. Create a new version to change questions."),
    ).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Save questions" })).not.toBeInTheDocument();
    expect(screen.queryByText("Choose file")).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Publish" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Create new version" })).toBeInTheDocument();
  });

  it("validates files before upload, shows progress and previews through authenticated fetch", async () => {
    const user = userEvent.setup({ applyAccept: false });
    detail();
    exams.getExam.mockResolvedValue(makeExam());
    let finish: () => void = () => undefined;
    exams.uploadExamFile.mockImplementation(async (_slug, _exam, _purpose, _file, onProgress) => {
      onProgress?.(40);
      await new Promise<void>((resolve) => (finish = resolve));
      return makeExam().current_version.files[1]!;
    });
    exams.fetchExamFile.mockResolvedValue(new Blob(["%PDF"]));

    render(<ExamDetailPage />);
    await screen.findByText("model-answer.pdf");
    const input = document.querySelector('input[type="file"]') as HTMLInputElement;

    await user.upload(input, new File(["<svg/>"], "drawing.svg", { type: "image/svg+xml" }));
    expect(screen.getByText("Choose a PDF, JPEG, PNG or WebP file.")).toBeInTheDocument();

    await user.upload(input, new File(["%PDF-1.4"], "answers.pdf", { type: "application/pdf" }));
    expect(await screen.findByText("Uploading... 40%")).toBeInTheDocument();
    finish();
    await waitFor(() => expect(screen.queryByText("Uploading... 40%")).not.toBeInTheDocument());

    await user.click(screen.getAllByRole("button", { name: /Download/ })[0]!);
    await waitFor(() =>
      expect(exams.fetchExamFile).toHaveBeenCalledWith(
        "alpha-tuition",
        EXAM_ID,
        expect.any(String),
        false,
      ),
    );
    expect(vi.mocked(csv.downloadFile)).toHaveBeenCalled();
  });

  it("shows tutors' class exams without management controls when they lack permission", async () => {
    detail("tutor");
    exams.getExam.mockResolvedValue(makeExam());
    const context = makeContext(["tutor"]);

    render(<ExamDetailPage />, {
      ...context,
      permissions: context.permissions.filter((p) => p !== "examinations.manage"),
    });

    expect(
      await screen.findByRole("heading", { name: "Grade 10 Science Term Test" }),
    ).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Mark ready" })).not.toBeInTheDocument();
  });

  it("treats unknown or unauthorized examinations as not found", async () => {
    detail();
    exams.getExam.mockRejectedValue(new ApiError("Not found", { code: "NOT_FOUND", status: 404 }));

    render(<ExamDetailPage />);

    expect(await screen.findByRole("link", { name: "Back to examinations" })).toBeInTheDocument();
  });

  it("renders in Sinhala", async () => {
    setTestLocale("si");
    detail();
    exams.getExam.mockResolvedValue(makeExam());

    render(<ExamDetailPage />);

    expect(await screen.findByRole("button", { name: "සූදානම් ලෙස සලකුණු කරන්න" })).toBeInTheDocument();
    expect(screen.getByText("ප්‍රශ්න සහ ලකුණු")).toBeInTheDocument();
  });
});
