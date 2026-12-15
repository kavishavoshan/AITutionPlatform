import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { StudentImportPage } from "@/features/academics/components/student-import-page";
import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { ApiError } from "@/lib/api/api-error";
import * as csv from "@/lib/csv";
import * as studentsService from "@/services/tenant/students-service";
import type { ImportPreview } from "@/types/academics";
import type { TenantContext } from "@/types/auth";

import { makeContext, makeUser } from "../../helpers/auth-fixtures";
import { resetNavigation, setLocation } from "../../helpers/navigation-mock";
import { createTestQueryClient, renderWithProviders, resetTestLocale } from "../../helpers/render";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/tenant/students-service");
vi.mock("@/lib/csv", async (original) => ({
  ...(await original<typeof import("@/lib/csv")>()),
  downloadFile: vi.fn(),
}));

const service = vi.mocked(studentsService);
const download = vi.mocked(csv.downloadFile);

function render(context: TenantContext = makeContext(["tenant_owner"])) {
  return renderWithProviders(
    <ActiveTenantProvider context={context}>
      <StudentImportPage />
    </ActiveTenantProvider>,
    createTestQueryClient({ status: "authenticated", user: makeUser() }),
  );
}

const file = (content = "name,email\nNimal,nimal@example.test\n", name = "students.csv") =>
  new File([content], name, { type: "text/csv" });

const validPreview: ImportPreview = {
  summary: { total: 2, valid: 2, invalid: 0 },
  rows: [
    {
      row: 2,
      status: "valid",
      name: "Nimal",
      email: "nimal@example.test",
      student_code: null,
      errors: [],
    },
    {
      row: 3,
      status: "valid",
      name: "Kamala",
      email: "kamala@example.test",
      student_code: "G10-1",
      errors: [],
    },
  ],
};

const invalidPreview: ImportPreview = {
  summary: { total: 2, valid: 1, invalid: 1 },
  rows: [
    validPreview.rows[0]!,
    {
      row: 3,
      status: "invalid",
      name: '=HYPERLINK("x")',
      email: "taken@example.test",
      student_code: null,
      errors: [{ field: "email", code: "ACCOUNT_EXISTS", message: "An account already exists." }],
    },
  ],
};

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
  setLocation("/t/alpha-tuition/owner/students/import", "", { workspace: "owner" });
});

describe("Student import", () => {
  it("rejects non-CSV and oversized files before uploading", async () => {
    const user = userEvent.setup({ applyAccept: false });
    render();

    const input = screen.getByLabelText("CSV file");
    await user.upload(input, file("x", "students.xlsx"));
    expect(screen.getByText("Choose a .csv file.")).toBeInTheDocument();

    await user.upload(input, file("x".repeat(512 * 1024 + 1)));
    expect(screen.getByText("The file is larger than 512 KB.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Check file" })).toBeDisabled();
    expect(service.previewStudentImport).not.toHaveBeenCalled();
  });

  it("blocks import while rows are invalid and exports a safe report", async () => {
    const user = userEvent.setup();
    service.previewStudentImport.mockResolvedValue(invalidPreview);
    render();

    await user.upload(screen.getByLabelText("CSV file"), file());
    await user.click(screen.getByRole("button", { name: "Check file" }));

    expect(await screen.findByText("email: An account already exists.")).toBeInTheDocument();
    expect(screen.getByText("1 with errors")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /^Import/ })).not.toBeInTheDocument();
    expect(screen.getByText(/Nothing has been imported/)).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "Download check report" }));
    const [content, name] = download.mock.calls[0]!;
    expect(name).toBe("student-import-report.csv");
    // The formula-like name is neutralized in the exported file.
    expect(String(content)).toContain(`"'=HYPERLINK(""x"")"`);
  });

  it("imports with one idempotency key per file and shows the result", async () => {
    const user = userEvent.setup();
    service.previewStudentImport.mockResolvedValue(validPreview);
    service.executeStudentImport
      .mockRejectedValueOnce(new ApiError("Timeout", { code: "NETWORK_ERROR", status: 0 }))
      .mockResolvedValueOnce({
        import: {
          public_id: "01KCSTVDENT000000000000077",
          total_rows: 2,
          created_count: 2,
          failed_count: 0,
          completed_at: "2027-01-05T00:00:00+00:00",
        },
        students: [
          {
            row: 2,
            public_id: "01KCSTVDENT000000000000078",
            student_code: "STU-000001",
            name: "Nimal",
          },
          {
            row: 3,
            public_id: "01KCSTVDENT000000000000079",
            student_code: "G10-1",
            name: "Kamala",
          },
        ],
      });
    render();

    await user.upload(screen.getByLabelText("CSV file"), file());
    await user.click(screen.getByRole("button", { name: "Check file" }));
    await user.click(await screen.findByRole("button", { name: "Import 2 students" }));

    expect(await screen.findByText("Check the file again before importing.")).toBeInTheDocument();

    // Retrying the same file reuses the key, so the server can refuse a duplicate.
    await user.click(screen.getByRole("button", { name: "Import 2 students" }));
    expect(await screen.findByText("2 students imported")).toBeInTheDocument();

    const keys = service.executeStudentImport.mock.calls.map(([, , key]) => key);
    expect(keys).toHaveLength(2);
    expect(keys[0]).toBe(keys[1]);
    expect(keys[0]).toMatch(/^[0-9a-f-]{36}$/);

    expect(screen.getByRole("link", { name: "Nimal" })).toHaveAttribute(
      "href",
      "/t/alpha-tuition/owner/students/01KCSTVDENT000000000000078",
    );
    expect(screen.getByText(/Imported students cannot sign in yet/)).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(/password:/i);
  });

  it("uses a new key for a different file", async () => {
    const user = userEvent.setup();
    service.previewStudentImport.mockResolvedValue(validPreview);
    service.executeStudentImport.mockRejectedValue(
      new ApiError("Invalid", { code: "IMPORT_INVALID", status: 422 }),
    );
    render();

    await user.upload(screen.getByLabelText("CSV file"), file());
    await user.click(screen.getByRole("button", { name: "Check file" }));
    await user.click(await screen.findByRole("button", { name: "Import 2 students" }));
    await screen.findByText(/some rows are invalid/i);

    await user.upload(screen.getByLabelText("CSV file"), file("name,email\nB,b@example.test\n"));
    await user.click(screen.getByRole("button", { name: "Check file" }));
    await user.click(await screen.findByRole("button", { name: "Import 2 students" }));

    await waitFor(() => expect(service.executeStudentImport).toHaveBeenCalledTimes(2));
    const keys = service.executeStudentImport.mock.calls.map(([, , key]) => key);
    expect(keys[0]).not.toBe(keys[1]);
  });

  it("lists rows refused at import time, which the preview cannot check", async () => {
    const user = userEvent.setup();
    service.previewStudentImport.mockResolvedValue(validPreview);
    service.executeStudentImport.mockRejectedValue(
      new ApiError("Invalid", {
        code: "IMPORT_INVALID",
        status: 422,
        fields: {
          "rows.3.email": ["This email address cannot be used for a new student account."],
          "rows.2.name": ["The name field is required."],
        },
      }),
    );
    render();

    await user.upload(screen.getByLabelText("CSV file"), file());
    await user.click(screen.getByRole("button", { name: "Check file" }));
    await user.click(await screen.findByRole("button", { name: "Import 2 students" }));

    const list = await screen.findByRole("list", { name: "Rows that cannot be imported" });
    const items = list.querySelectorAll("li");
    expect(items[0]).toHaveTextContent("Row 2, name: The name field is required.");
    expect(items[1]).toHaveTextContent(
      "Row 3, email: This email address cannot be used for a new student account.",
    );
  });

  it("shows the original result when a retried import was already completed", async () => {
    const user = userEvent.setup();
    service.previewStudentImport.mockResolvedValue(validPreview);
    service.executeStudentImport.mockResolvedValue({
      replayed: true,
      import: {
        public_id: "01KCSTVDENT000000000000077",
        total_rows: 2,
        created_count: 2,
        failed_count: 0,
        completed_at: "2027-01-05T00:00:00+00:00",
      },
      students: [],
    });
    render();

    await user.upload(screen.getByLabelText("CSV file"), file());
    await user.click(screen.getByRole("button", { name: "Check file" }));
    await user.click(await screen.findByRole("button", { name: "Import 2 students" }));

    expect(await screen.findByText(/had already been imported/)).toBeInTheDocument();
  });

  it("downloads the template", async () => {
    const user = userEvent.setup();
    const blob = new Blob(["student_code,name,email\r\n"]);
    service.downloadImportTemplate.mockResolvedValue(blob);
    render();

    await user.click(screen.getByRole("button", { name: "Download template" }));

    await waitFor(() => expect(download).toHaveBeenCalledWith(blob, "student-import-template.csv"));
  });

  it("is not available to tutors", () => {
    setLocation("/t/alpha-tuition/tutor/students/import", "", { workspace: "tutor" });
    render(makeContext(["tutor"]));

    expect(screen.queryByLabelText("CSV file")).not.toBeInTheDocument();
    expect(screen.getByText(/access/i)).toBeInTheDocument();
  });
});
