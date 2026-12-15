import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { AiSettingsSection } from "@/features/ai/components/ai-settings-section";
import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { ExamDetailPage } from "@/features/exams/components/exam-detail-page";
import { MarkingSchemeEditorPage } from "@/features/exams/components/marking-scheme-editor-page";
import { ApiError } from "@/lib/api/api-error";
import * as aiService from "@/services/tenant/ai-settings-service";
import * as examsService from "@/services/tenant/exams-service";
import type { TenantContext } from "@/types/auth";
import type { AiSettings } from "@/types/exams";

import { makeContext, makeUser } from "../../helpers/auth-fixtures";
import { EXAM_ID, SCHEME_ID, makeExam, makeFile, makeScheme } from "../../helpers/exam-fixtures";
import { resetNavigation, setLocation } from "../../helpers/navigation-mock";
import {
  createTestQueryClient,
  renderWithProviders,
  resetTestLocale,
  setTestLocale,
} from "../../helpers/render";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/tenant/exams-service");
vi.mock("@/services/tenant/ai-settings-service");
vi.mock("sonner", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

const exams = vi.mocked(examsService);
const ai = vi.mocked(aiService);
const FAKE_KEY = "AIzaFAKEunitTestKey0000000000000000000099";

function render(ui: React.ReactElement, context: TenantContext = makeContext(["tenant_owner"])) {
  return renderWithProviders(
    <ActiveTenantProvider context={context}>{ui}</ActiveTenantProvider>,
    createTestQueryClient({ status: "authenticated", user: makeUser() }),
  );
}

function makeAiSettings(overrides: Partial<AiSettings> = {}): AiSettings {
  return {
    provider: "gemini",
    billing_mode: "tenant_key",
    enabled: false,
    model_code: null,
    models: [{ code: "gemini-3.5-flash-lite", name: "Gemini 3.5 Flash-Lite (primary)" }],
    credential: { configured: false, hint: null, added_at: null },
    budget: { unit: null, monthly_limit: null, current_period: null },
    environment_provider: "gemini",
    availability: { available: false, code: "AI_CREDENTIAL_MISSING" },
    lock_version: 1,
    ...overrides,
  };
}

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
  exams.listSchemes.mockResolvedValue([]);
  exams.listExtractions.mockResolvedValue([]);
  setLocation(`/t/alpha-tuition/owner/examinations/${EXAM_ID}`, "", {
    workspace: "owner",
    examId: EXAM_ID,
  });
});

describe("File inspection status", () => {
  it("shows checking, rejected and development states and only opens ready files", async () => {
    exams.getExam.mockResolvedValue(
      makeExam(
        {},
        {
          files: [
            makeFile({
              public_id: "01KCF11E000000000000000001",
              original_name: "pending.pdf",
              status: "pending",
              usable: false,
              validation_status: "pending",
              scan_status: "pending",
              page_count: null,
            }),
            makeFile({
              public_id: "01KCF11E000000000000000002",
              original_name: "infected.pdf",
              status: "rejected",
              usable: false,
              scan_status: "infected",
              rejection_code: "MALWARE_DETECTED",
            }),
            makeFile({
              public_id: "01KCF11E000000000000000003",
              original_name: "dev.pdf",
              scan_status: "not_scanned",
              scanner: "bypass",
            }),
          ],
        },
      ),
    );

    render(<ExamDetailPage />);

    const pending = (await screen.findByText("pending.pdf")).closest("li")!;
    expect(within(pending).getByText("Checking…")).toBeInTheDocument();
    expect(within(pending).queryByRole("button", { name: /preview/i })).not.toBeInTheDocument();
    expect(within(pending).queryByRole("button", { name: /download/i })).not.toBeInTheDocument();

    const rejected = screen.getByText("infected.pdf").closest("li")!;
    expect(within(rejected).getByText("Rejected")).toBeInTheDocument();
    expect(within(rejected).getByText(/malware scanner flagged this file/i)).toBeInTheDocument();
    expect(within(rejected).queryByRole("button", { name: /preview/i })).not.toBeInTheDocument();

    // A development bypass is never presented as scanned.
    const bypass = screen.getByText("dev.pdf").closest("li")!;
    expect(within(bypass).getByText(/not malware-scanned/i)).toBeInTheDocument();
    expect(within(bypass).getByRole("button", { name: /preview/i })).toBeInTheDocument();
  });

  it("polls while files are pending and stops when they are ready", async () => {
    const pending = makeExam(
      {},
      { files: [makeFile({ status: "pending", scan_status: "pending", usable: false })] },
    );
    const ready = makeExam({}, { files: [makeFile()] });
    exams.getExam.mockResolvedValueOnce(pending).mockResolvedValue(ready);

    render(<ExamDetailPage />);

    expect(await screen.findByText("Checking…")).toBeInTheDocument();
    await waitFor(() => expect(screen.getByText("Checked")).toBeInTheDocument(), { timeout: 6000 });
    const calls = exams.getExam.mock.calls.length;
    await new Promise((resolve) => setTimeout(resolve, 3500));
    expect(exams.getExam.mock.calls.length).toBe(calls);
  }, 15_000);
});

describe("AI settings (owner)", () => {
  it("never shows the saved key and clears a submitted key from the form", async () => {
    const user = userEvent.setup();
    ai.getAiSettings.mockResolvedValue(makeAiSettings());
    ai.replaceAiCredential.mockResolvedValue(
      makeAiSettings({ credential: { configured: true, hint: "0099", added_at: null } }),
    );

    render(<AiSettingsSection />);

    expect(await screen.findByText("Add an API key")).toBeInTheDocument();
    const input = screen.getByLabelText("Gemini API key");
    expect(input).toHaveAttribute("type", "password");
    await user.type(input, FAKE_KEY);
    await user.click(screen.getByRole("button", { name: "Save key" }));

    expect(ai.replaceAiCredential).toHaveBeenCalledWith("alpha-tuition", FAKE_KEY);
    expect(input).toHaveValue("");
    expect(await screen.findByText("An API key is saved (ends in 0099).")).toBeInTheDocument();
    expect(document.body.textContent).not.toContain(FAKE_KEY);
    expect(window.localStorage.length + window.sessionStorage.length).toBe(0);
  });

  it("validates the key and the budget pair before sending", async () => {
    const user = userEvent.setup();
    ai.getAiSettings.mockResolvedValue(makeAiSettings());

    render(<AiSettingsSection />);

    await user.type(await screen.findByLabelText("Gemini API key"), "short key!");
    await user.click(screen.getByRole("button", { name: "Save key" }));
    expect(await screen.findByText("Enter a valid Gemini API key.")).toBeInTheDocument();
    expect(ai.replaceAiCredential).not.toHaveBeenCalled();

    await user.type(screen.getByLabelText("Monthly limit"), "5000");
    await user.click(screen.getByRole("button", { name: "Save AI settings" }));
    expect(
      await screen.findByText("Choose a unit and enter a limit, or leave both empty."),
    ).toBeInTheDocument();
    expect(ai.updateAiSettings).not.toHaveBeenCalled();

    await user.selectOptions(screen.getByLabelText("Budget unit"), "TOKENS");
    await user.click(screen.getByRole("button", { name: "Save AI settings" }));
    await waitFor(() =>
      expect(ai.updateAiSettings).toHaveBeenCalledWith("alpha-tuition", {
        lock_version: 1,
        enabled: false,
        model_code: null,
        budget_unit: "TOKENS",
        monthly_budget_limit: "5000",
      }),
    );
  });

  it("labels the test provider and works in Sinhala", async () => {
    setTestLocale("si");
    ai.getAiSettings.mockResolvedValue(
      makeAiSettings({
        environment_provider: "fake",
        availability: { available: true, code: null },
      }),
    );

    render(<AiSettingsSection />);

    expect(await screen.findByText("පරීක්ෂණ සපයන්නා සක්‍රියයි (සංවර්ධන)")).toBeInTheDocument();
    expect(screen.getByText("භාවිතයට සූදානම්")).toBeInTheDocument();
  });
});

describe("AI suggestion labelling and conflict recovery", () => {
  function editor() {
    setLocation(`/t/alpha-tuition/owner/examinations/${EXAM_ID}/marking-schemes/${SCHEME_ID}`, "", {
      workspace: "owner",
      examId: EXAM_ID,
      schemeId: SCHEME_ID,
    });
  }

  it("marks drafts produced by the test provider", async () => {
    editor();
    exams.getScheme.mockResolvedValue(makeScheme({ source: "ai_extraction", ai_provider: "fake" }));

    render(<MarkingSchemeEditorPage />);

    expect(await screen.findByText("Test provider output")).toBeInTheDocument();
    expect(screen.getByText(/not from Gemini/i)).toBeInTheDocument();
  });

  it("offers to load the latest version after a stale save", async () => {
    const user = userEvent.setup();
    editor();
    exams.getScheme.mockResolvedValue(makeScheme());
    exams.saveScheme.mockRejectedValue(
      new ApiError("Stale.", { code: "STALE_SCHEME", status: 409 }),
    );

    render(<MarkingSchemeEditorPage />);

    const answer = await screen.findByLabelText(/model answer/i, { selector: "textarea" });
    await user.type(answer, "x");
    await user.click(screen.getByRole("button", { name: /save/i }));

    const reload = await screen.findByRole("button", { name: "Load the latest version" });
    const before = exams.getScheme.mock.calls.length;
    await user.click(reload);
    await waitFor(() => expect(exams.getScheme.mock.calls.length).toBeGreaterThan(before));
  });
});
