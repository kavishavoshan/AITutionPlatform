import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { StudentDetailPage } from "@/features/academics/components/student-detail-page";
import { StudentsPage } from "@/features/academics/components/students-page";
import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { ApiError } from "@/lib/api/api-error";
import * as studentsService from "@/services/tenant/students-service";
import type { Student } from "@/types/academics";
import type { TenantContext } from "@/types/auth";

import { makeClass, makeLimitedStudent, makeStudent } from "../../helpers/academic-fixtures";
import { makeContext, makeUser } from "../../helpers/auth-fixtures";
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
vi.mock("@/services/tenant/students-service");
vi.mock("sonner", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

const service = vi.mocked(studentsService);

function page(students: Student[]) {
  return { students, pagination: pagination(students.length) };
}

function render(ui: React.ReactElement, context: TenantContext = makeContext(["tenant_owner"])) {
  return renderWithProviders(
    <ActiveTenantProvider context={context}>{ui}</ActiveTenantProvider>,
    createTestQueryClient({ status: "authenticated", user: makeUser() }),
  );
}

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
  setLocation("/t/alpha-tuition/owner/students", "", { workspace: "owner" });
});

describe("Students list", () => {
  it("shows owners the full list with import and registration", async () => {
    service.listStudents.mockResolvedValue(
      page([makeStudent({ name: "Nimal Perera", email: "nimal@example.test" })]),
    );

    render(<StudentsPage />);

    const table = await screen.findByRole("table");
    expect(within(table).getByRole("link", { name: "Nimal Perera" })).toHaveAttribute(
      "href",
      expect.stringMatching(/^\/t\/alpha-tuition\/owner\/students\/01KC/),
    );
    expect(within(table).getByText("nimal@example.test")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Register student" })).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Import CSV" })).toHaveAttribute(
      "href",
      "/t/alpha-tuition/owner/students/import",
    );
  });

  it("gives tutors a read-only list without contact details", async () => {
    setLocation("/t/alpha-tuition/tutor/students", "", { workspace: "tutor" });
    service.listStudents.mockResolvedValue(page([makeLimitedStudent({ name: "Kamala" })]));

    render(<StudentsPage />, makeContext(["tutor"]));

    await screen.findByRole("table");
    expect(screen.queryByRole("button", { name: "Register student" })).not.toBeInTheDocument();
    expect(screen.queryByRole("link", { name: "Import CSV" })).not.toBeInTheDocument();
    expect(screen.getByPlaceholderText("Search by name or code")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Kamala" })).toHaveAttribute(
      "href",
      expect.stringMatching(/^\/t\/alpha-tuition\/tutor\/students\//),
    );
  });

  it("filters by status and shows empty and error states", async () => {
    const user = userEvent.setup();
    service.listStudents.mockResolvedValue(page([]));

    render(<StudentsPage />);

    expect(await screen.findByText("No students yet")).toBeInTheDocument();
    await user.selectOptions(screen.getByLabelText("Status"), "inactive");
    await waitFor(() =>
      expect(service.listStudents).toHaveBeenLastCalledWith(
        "alpha-tuition",
        expect.objectContaining({ status: "inactive", page: 1 }),
        20,
        expect.anything(),
      ),
    );
    expect(await screen.findByText("No matching students")).toBeInTheDocument();
  });

  it("shows a retryable error", async () => {
    service.listStudents.mockRejectedValue(
      new ApiError("Boom", { code: "SERVER_ERROR", status: 500 }),
    );

    render(<StudentsPage />);

    expect(await screen.findByRole("button", { name: "Try again" })).toBeInTheDocument();
  });

  it("renders in Sinhala", async () => {
    setTestLocale("si");
    service.listStudents.mockResolvedValue(page([makeStudent()]));

    render(<StudentsPage />);

    expect(await screen.findByRole("heading", { name: "සිසුන්" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "සිසුවෙකු ලියාපදිංචි කරන්න" })).toBeInTheDocument();
  });
});

describe("Student registration", () => {
  it("validates, registers and shows the temporary password once", async () => {
    const user = userEvent.setup();
    service.listStudents.mockResolvedValue(page([]));
    service.registerStudent.mockResolvedValue({
      student: makeStudent({ name: "Nimal", student_code: "STU-000001" }),
      temporary_password: "Temp-Password-For-Nimal-1",
    });

    render(<StudentsPage />);
    await user.click(await screen.findByRole("button", { name: "Register student" }));
    const dialog = await screen.findByRole("dialog");

    await user.click(within(dialog).getByRole("button", { name: "Register" }));
    expect(await within(dialog).findByText("Enter a name.")).toBeInTheDocument();
    expect(service.registerStudent).not.toHaveBeenCalled();

    await user.type(within(dialog).getByLabelText("Name"), "Nimal");
    await user.type(within(dialog).getByLabelText("Email (sign-in)"), "nimal@example.test");
    await user.click(within(dialog).getByRole("button", { name: "Register" }));

    expect(await within(dialog).findByTestId("temporary-password")).toHaveTextContent(
      "Temp-Password-For-Nimal-1",
    );
    expect(within(dialog).getByText("Nimal registered as STU-000001")).toBeInTheDocument();
    expect(service.registerStudent).toHaveBeenCalledWith(
      "alpha-tuition",
      expect.objectContaining({ name: "Nimal", email: "nimal@example.test" }),
    );

    // Closing discards the password; reopening shows an empty form.
    await user.click(within(dialog).getByRole("button", { name: "Done" }));
    await user.click(screen.getByRole("button", { name: "Register student" }));
    const reopened = await screen.findByRole("dialog");
    expect(within(reopened).queryByTestId("temporary-password")).not.toBeInTheDocument();
    expect(within(reopened).getByLabelText("Name")).toHaveValue("");
    expect(document.body.textContent).not.toContain("Temp-Password-For-Nimal-1");
    expect(JSON.stringify(window.localStorage)).not.toContain("Temp-Password");
    expect(JSON.stringify(window.sessionStorage)).not.toContain("Temp-Password");
  });

  it("explains conflicts without creating anything", async () => {
    const user = userEvent.setup();
    service.listStudents.mockResolvedValue(page([]));
    service.registerStudent.mockRejectedValue(
      new ApiError("Exists", { code: "ACCOUNT_EXISTS", status: 409 }),
    );

    render(<StudentsPage />);
    await user.click(await screen.findByRole("button", { name: "Register student" }));
    const dialog = await screen.findByRole("dialog");
    await user.type(within(dialog).getByLabelText("Name"), "Nimal");
    await user.type(within(dialog).getByLabelText("Email (sign-in)"), "taken@example.test");
    await user.click(within(dialog).getByRole("button", { name: "Register" }));

    expect(await within(dialog).findByRole("alert")).toHaveTextContent(/already exists/i);
    expect(within(dialog).queryByTestId("temporary-password")).not.toBeInTheDocument();
  });
});

describe("Student detail", () => {
  const student = makeStudent({
    name: "Nimal Perera",
    credentials_issued: false,
    contact_phone: "0771234567",
  });

  beforeEach(() => {
    setLocation(`/t/alpha-tuition/owner/students/${student.public_id}`, "", {
      workspace: "owner",
      studentId: student.public_id,
    });
    service.getStudentClasses.mockResolvedValue([
      {
        class: makeClass({ name: "Grade 10 Maths" }),
        status: "active",
        enrolled_at: "2027-01-10T00:00:00+00:00",
        ended_at: null,
      },
    ]);
  });

  it("shows details, classes and administrator controls", async () => {
    service.getStudent.mockResolvedValue(student);

    render(<StudentDetailPage />);

    expect(await screen.findByRole("heading", { name: "Nimal Perera" })).toBeInTheDocument();
    expect(screen.getByText("0771234567")).toBeInTheDocument();
    expect(screen.getByText("No password issued yet")).toBeInTheDocument();
    expect(await screen.findByRole("link", { name: "Grade 10 Maths" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Issue temporary password" })).toBeInTheDocument();
  });

  it("issues credentials and discards the password when closed", async () => {
    const user = userEvent.setup();
    service.getStudent.mockResolvedValue(student);
    service.issueTemporaryPassword.mockResolvedValue({
      student: { ...student, credentials_issued: true },
      temporary_password: "Issued-Temp-Password-99",
    });

    render(<StudentDetailPage />);
    await user.click(await screen.findByRole("button", { name: "Issue temporary password" }));
    const dialog = await screen.findByRole("dialog");
    expect(service.issueTemporaryPassword).not.toHaveBeenCalled();

    await user.click(within(dialog).getByRole("button", { name: "Generate password" }));
    expect(await within(dialog).findByTestId("temporary-password")).toHaveTextContent(
      "Issued-Temp-Password-99",
    );

    await user.click(within(dialog).getByRole("button", { name: "Done" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(document.body.textContent).not.toContain("Issued-Temp-Password-99");
  });

  it("deactivates with confirmation and an optional reason", async () => {
    const user = userEvent.setup();
    service.getStudent.mockResolvedValue(student);
    service.setStudentActive.mockResolvedValue({ ...student, status: "inactive" });

    render(<StudentDetailPage />);
    await user.click(await screen.findByRole("button", { name: "Deactivate student" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText("Deactivate this student?")).toBeInTheDocument();
    await user.type(within(dialog).getByRole("textbox"), "Left");
    await user.click(within(dialog).getByRole("button", { name: "Deactivate student" }));

    await waitFor(() =>
      expect(service.setStudentActive).toHaveBeenCalledWith(
        "alpha-tuition",
        student.public_id,
        false,
        "Left",
      ),
    );
  });

  it("saves profile changes", async () => {
    const user = userEvent.setup();
    service.getStudent.mockResolvedValue(student);
    service.updateStudent.mockResolvedValue({ ...student, academic_level: "Grade 11" });

    render(<StudentDetailPage />);
    const level = await screen.findByLabelText("Grade or level");
    await user.clear(level);
    await user.type(level, "Grade 11");
    await user.click(screen.getByRole("button", { name: "Save" }));

    await waitFor(() =>
      expect(service.updateStudent).toHaveBeenCalledWith(
        "alpha-tuition",
        student.public_id,
        expect.objectContaining({ academic_level: "Grade 11", display_name: "Nimal Perera" }),
      ),
    );
  });

  it("shows tutors a read-only view", async () => {
    setLocation(`/t/alpha-tuition/tutor/students/${student.public_id}`, "", {
      workspace: "tutor",
      studentId: student.public_id,
    });
    service.getStudent.mockResolvedValue(makeLimitedStudent({ name: "Nimal Perera" }));

    render(<StudentDetailPage />, makeContext(["tutor"]));

    expect(await screen.findByRole("heading", { name: "Nimal Perera" })).toBeInTheDocument();
    expect(
      screen.getByText("Contact details are visible only to tuition business owners."),
    ).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /temporary password/i })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Deactivate student" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Save" })).not.toBeInTheDocument();
  });

  it("treats unknown or out-of-scope students as not found", async () => {
    service.getStudent.mockRejectedValue(
      new ApiError("Not found", { code: "NOT_FOUND", status: 404 }),
    );

    render(<StudentDetailPage />);

    expect(await screen.findByRole("link", { name: "Back to students" })).toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "Nimal Perera" })).not.toBeInTheDocument();
  });

  it("does not request malformed identifiers", async () => {
    setLocation("/t/alpha-tuition/owner/students/not-an-id", "", {
      workspace: "owner",
      studentId: "not-an-id",
    });

    render(<StudentDetailPage />);

    expect(await screen.findByRole("link", { name: "Back to students" })).toBeInTheDocument();
    expect(service.getStudent).not.toHaveBeenCalled();
  });
});
