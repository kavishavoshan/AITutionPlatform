import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { ExaminationsRoute } from "@/features/exams/components/exams-page";
import { StaffSubmissionDetailPage } from "@/features/submissions/components/staff-submission-detail-page";
import { StaffSubmissionsPage } from "@/features/submissions/components/staff-submissions-page";
import { StudentExamDetailPage } from "@/features/submissions/components/student-exam-detail-page";
import { StudentSubmissionPage } from "@/features/submissions/components/student-submission-page";
import { ApiError } from "@/lib/api/api-error";
import * as csv from "@/lib/csv";
import * as service from "@/services/tenant/submissions-service";
import type { TenantContext } from "@/types/auth";

import { makeContext, makeUser } from "../../helpers/auth-fixtures";
import { navigation, resetNavigation, setLocation } from "../../helpers/navigation-mock";
import {
  createTestQueryClient,
  renderWithProviders,
  resetTestLocale,
  setTestLocale,
} from "../../helpers/render";
import {
  makeAnswerFile,
  makeRosterRow,
  makeStaffSubmission,
  makeStudentExam,
  makeSubmission,
  rosterMeta,
  S_EXAM,
  STUDENT_ID,
  SUB_ID,
} from "../../helpers/submission-fixtures";
import { pagination } from "../../helpers/tenant-admin-fixtures";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/tenant/submissions-service");
vi.mock("@/lib/csv", async (original) => ({
  ...(await original<typeof import("@/lib/csv")>()),
  downloadFile: vi.fn(),
}));
vi.mock("sonner", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

const api = vi.mocked(service);

function render(ui: React.ReactElement, context: TenantContext = makeContext(["student"])) {
  return renderWithProviders(
    <ActiveTenantProvider context={context}>{ui}</ActiveTenantProvider>,
    createTestQueryClient({ status: "authenticated", user: makeUser() }),
  );
}

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
});

describe("Student examination portal", () => {
  it("lists the student's examinations with availability and submission state", async () => {
    setLocation("/t/alpha-tuition/student/examinations", "", { workspace: "student" });
    api.listMyExams.mockResolvedValue({
      exams: [
        makeStudentExam({ my_submission: { state: "submitted", draft: null, latest: null } }),
      ],
      pagination: pagination(1),
    });

    render(<ExaminationsRoute />);

    const card = await screen.findByRole("link", { name: /Grade 10 Science Term Test/ });
    expect(card).toHaveAttribute("href", `/t/alpha-tuition/student/examinations/${S_EXAM}`);
    expect(within(card).getByText("Open")).toBeInTheDocument();
    expect(within(card).getByText("Submitted")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "New examination" })).not.toBeInTheDocument();
  });

  it("downloads the question paper as a Blob and starts a submission", async () => {
    const user = userEvent.setup();
    setLocation(`/t/alpha-tuition/student/examinations/${S_EXAM}`, "", {
      workspace: "student",
      examId: S_EXAM,
    });
    api.getMyExam.mockResolvedValue(makeStudentExam());
    api.fetchQuestionPaper.mockResolvedValue(new Blob(["%PDF"]));
    api.startSubmission.mockResolvedValue(makeSubmission({ phase: "empty", files: [] }));

    render(<StudentExamDetailPage />);

    await user.click(await screen.findByRole("button", { name: "Download paper.pdf" }));
    expect(api.fetchQuestionPaper).toHaveBeenCalledWith(
      "alpha-tuition",
      S_EXAM,
      "01KCF11E000000000000000009",
      false,
    );
    expect(csv.downloadFile).toHaveBeenCalled();

    await user.click(screen.getByRole("button", { name: "Start answer submission" }));
    await waitFor(() =>
      expect(navigation.router.push).toHaveBeenCalledWith(
        `/t/alpha-tuition/student/submissions/${SUB_ID}`,
      ),
    );
  });

  it("hides the paper before opening and shows Sinhala text", async () => {
    setTestLocale("si");
    setLocation(`/t/alpha-tuition/student/examinations/${S_EXAM}`, "", {
      workspace: "student",
      examId: S_EXAM,
    });
    api.getMyExam.mockResolvedValue(
      makeStudentExam({
        availability: "upcoming",
        question_papers: [],
        questions: [],
        can_start: false,
      }),
    );

    render(<StudentExamDetailPage />);

    expect(await screen.findByText("විභාගය විවෘත වූ විට ප්‍රශ්න පත්‍රය ලබා ගත හැක.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /අරඹන්න/ })).not.toBeInTheDocument();
  });
});

describe("Answer submission", () => {
  function open() {
    setLocation(`/t/alpha-tuition/student/submissions/${SUB_ID}`, "", {
      workspace: "student",
      submissionId: SUB_ID,
    });
  }

  it("blocks submission while files are being checked", async () => {
    open();
    api.getMySubmission.mockResolvedValue(
      makeSubmission({
        phase: "inspecting",
        files: [makeAnswerFile({ status: "pending", usable: false, page_count: null })],
      }),
    );

    render(<StudentSubmissionPage />);

    expect(await screen.findByText("Checking your files…")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Submit answers" })).toBeDisabled();
    expect(screen.queryByRole("button", { name: /preview/i })).not.toBeInTheDocument();
  });

  it("uploads files in order, offers the camera and reorders pages", async () => {
    const user = userEvent.setup();
    open();
    api.getMySubmission.mockResolvedValue(makeSubmission());
    api.uploadAnswerFile.mockResolvedValue(makeSubmission());
    api.reorderAnswerFiles.mockResolvedValue(makeSubmission());

    const { container } = render(<StudentSubmissionPage />);
    await screen.findByText("Ready to submit");

    expect(container.querySelector('input[capture="environment"]')).not.toBeNull();
    const input = container.querySelector('input[type="file"][multiple]') as HTMLInputElement;
    const first = new File(["a"], "a.jpg", { type: "image/jpeg" });
    const second = new File(["b"], "b.pdf", { type: "application/pdf" });
    await user.upload(input, [first, second]);
    await waitFor(() => expect(api.uploadAnswerFile).toHaveBeenCalledTimes(2));
    expect(api.uploadAnswerFile.mock.calls.map((call) => (call[2] as File).name)).toEqual([
      "a.jpg",
      "b.pdf",
    ]);

    await user.click(screen.getByRole("button", { name: "Move page-2.jpg up" }));
    expect(api.reorderAnswerFiles).toHaveBeenCalledWith(
      "alpha-tuition",
      SUB_ID,
      ["01KCF11E000000000000000002", "01KCF11E000000000000000001"],
      4,
    );
    expect(window.localStorage.length + window.sessionStorage.length).toBe(0);
  });

  it("confirms the page order before finalizing and shows the receipt", async () => {
    const user = userEvent.setup();
    open();
    const submitted = makeSubmission({
      status: "submitted",
      phase: "submitted",
      submitted_at: "2027-01-06T04:00:00+00:00",
    });
    api.getMySubmission.mockResolvedValueOnce(makeSubmission()).mockResolvedValue(submitted);
    api.finalizeSubmission.mockResolvedValue(submitted);

    render(<StudentSubmissionPage />);

    await user.click(await screen.findByRole("button", { name: "Submit answers" }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByText(/1\. page-1\.jpg, 2\. page-2\.jpg/)).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: "Submit answers" }));

    expect(api.finalizeSubmission).toHaveBeenCalledWith("alpha-tuition", SUB_ID, 4);
    expect(await screen.findByText(/Answers submitted/)).toBeInTheDocument();
    expect(screen.getByText(`Reference: ${SUB_ID}`)).toBeInTheDocument();
  });

  it("lets students remove only rejected files during the grace period", async () => {
    const user = userEvent.setup();
    open();
    const schedule = { ...makeSubmission().schedule, availability: "closed" as const };
    api.getMySubmission.mockResolvedValue(
      makeSubmission({
        phase: "has_rejected",
        schedule,
        files: [
          makeAnswerFile(),
          makeAnswerFile({
            public_id: "01KCF11E000000000000000002",
            original_name: "bad.jpg",
            status: "rejected",
            usable: false,
            rejection_code: "MALWARE_DETECTED",
          }),
        ],
      }),
    );
    api.removeAnswerFile.mockResolvedValue(makeSubmission({ schedule }));

    render(<StudentSubmissionPage />);

    expect(
      await screen.findByText(/Remove the rejected file to submit your remaining pages/),
    ).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Remove page-1.jpg" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Move/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Choose files" })).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Remove bad.jpg" }));
    expect(api.removeAnswerFile).toHaveBeenCalledWith(
      "alpha-tuition",
      SUB_ID,
      "01KCF11E000000000000000002",
    );
  });

  it("explains stale drafts and offers to reload", async () => {
    const user = userEvent.setup();
    open();
    api.getMySubmission.mockResolvedValue(makeSubmission());
    api.finalizeSubmission.mockRejectedValue(
      new ApiError("Stale.", { code: "STALE_SUBMISSION", status: 409 }),
    );

    render(<StudentSubmissionPage />);

    await user.click(await screen.findByRole("button", { name: "Submit answers" }));
    await user.click(
      within(screen.getByRole("dialog")).getByRole("button", { name: "Submit answers" }),
    );
    const reload = await screen.findByRole("button", { name: "Load the latest version" });
    const before = api.getMySubmission.mock.calls.length;
    await user.click(reload);
    await waitFor(() => expect(api.getMySubmission.mock.calls.length).toBeGreaterThan(before));
  });
});

describe("Staff submission monitoring", () => {
  it("shows counts, submitted and outstanding students and allows resubmission", async () => {
    const user = userEvent.setup();
    setLocation(`/t/alpha-tuition/owner/examinations/${S_EXAM}/submissions`, "", {
      workspace: "owner",
      examId: S_EXAM,
    });
    api.listExamSubmissions.mockResolvedValue({
      rows: [
        makeRosterRow(),
        makeRosterRow({
          student: {
            public_id: "01KCSTVDENT000000000000002",
            student_code: "STU-0002",
            display_name: "Kamala",
          },
          state: "not_started",
          latest: null,
          attempts_used: 0,
        }),
      ],
      pagination: pagination(2),
      meta: rosterMeta,
    });
    api.allowResubmission.mockResolvedValue({ attempts_allowed: 2 });

    render(<StaffSubmissionsPage />, makeContext(["tenant_owner"]));

    // The table (desktop) and the card list (mobile) both render in jsdom; check the table.
    const table = await screen.findByRole("table");
    expect(within(table).getByText("Nimal Perera")).toBeInTheDocument();
    expect(screen.getByText("Outstanding", { selector: "dt" }).nextSibling).toHaveTextContent("1");
    expect(screen.getByRole("list", { name: "Submissions" })).toBeInTheDocument();
    expect(within(table).getByRole("link", { name: "View" })).toHaveAttribute(
      "href",
      `/t/alpha-tuition/owner/examinations/${S_EXAM}/submissions/${SUB_ID}`,
    );

    await user.click(within(table).getByRole("button", { name: "Allow resubmission" }));
    await user.click(
      within(screen.getByRole("dialog")).getByRole("button", { name: "Allow resubmission" }),
    );
    expect(api.allowResubmission).toHaveBeenCalledWith("alpha-tuition", S_EXAM, STUDENT_ID);
  });

  it("shows a finalized submission with its fingerprints read-only", async () => {
    setLocation(`/t/alpha-tuition/tutor/examinations/${S_EXAM}/submissions/${SUB_ID}`, "", {
      workspace: "tutor",
      examId: S_EXAM,
      submissionId: SUB_ID,
    });
    api.getExamSubmission.mockResolvedValue(makeStaffSubmission());

    render(<StaffSubmissionDetailPage />, makeContext(["tutor"]));

    expect(await screen.findByText("Nimal Perera")).toBeInTheDocument();
    expect(screen.getByText("a".repeat(64))).toBeInTheDocument();
    expect(screen.getByText("b".repeat(64))).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /submit|mark/i })).not.toBeInTheDocument();
  });

  it("never renders staff pages in the student workspace", async () => {
    setLocation(`/t/alpha-tuition/student/examinations/${S_EXAM}/submissions`, "", {
      workspace: "student",
      examId: S_EXAM,
    });

    render(<StaffSubmissionsPage />);

    expect(api.listExamSubmissions).not.toHaveBeenCalled();
  });
});
