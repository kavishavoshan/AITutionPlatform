import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ClassDetailPage } from "@/features/academics/components/class-detail-page";
import { ClassesRoute } from "@/features/academics/components/classes-route";
import { SubjectsPage } from "@/features/academics/components/subjects-page";
import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { ApiError } from "@/lib/api/api-error";
import * as classesService from "@/services/tenant/classes-service";
import * as studentsService from "@/services/tenant/students-service";
import * as usersService from "@/services/tenant/users-service";
import type { TenantContext } from "@/types/auth";

import {
  makeClass,
  makeRosterEntry,
  makeStudent,
  makeSubject,
} from "../../helpers/academic-fixtures";
import { makeContext, makeUser } from "../../helpers/auth-fixtures";
import { resetNavigation, setLocation } from "../../helpers/navigation-mock";
import {
  createTestQueryClient,
  renderWithProviders,
  resetTestLocale,
  setTestLocale,
} from "../../helpers/render";
import { makeTenantUser, pagination } from "../../helpers/tenant-admin-fixtures";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/tenant/classes-service");
vi.mock("@/services/tenant/students-service");
vi.mock("@/services/tenant/users-service");
vi.mock("sonner", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

const classes = vi.mocked(classesService);
const students = vi.mocked(studentsService);
const users = vi.mocked(usersService);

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
  classes.listSubjects.mockResolvedValue({ subjects: [], pagination: pagination(0) });
  users.listTenantUsers.mockResolvedValue({ users: [], pagination: pagination(0) });
});

describe("Subjects", () => {
  it("creates a subject with validation", async () => {
    const user = userEvent.setup();
    classes.saveSubject.mockResolvedValue(makeSubject({ code: "SCI", name: "Science" }));

    render(<SubjectsPage />);
    expect(await screen.findByText("No subjects")).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "New subject" }));
    const dialog = await screen.findByRole("dialog");
    await user.click(within(dialog).getByRole("button", { name: "Save" }));
    expect(await within(dialog).findByText("Enter a code.")).toBeInTheDocument();

    await user.type(within(dialog).getByLabelText("Code"), "SCI");
    await user.type(within(dialog).getByLabelText("Name"), "Science");
    await user.click(within(dialog).getByRole("button", { name: "Save" }));

    await waitFor(() =>
      expect(classes.saveSubject).toHaveBeenCalledWith("alpha-tuition", null, {
        code: "SCI",
        name: "Science",
        description: "",
      }),
    );
  });

  it("deactivates with a confirmation that keeps its wording", async () => {
    const user = userEvent.setup();
    const subject = makeSubject({ name: "Science" });
    classes.listSubjects.mockResolvedValue({ subjects: [subject], pagination: pagination(1) });
    classes.setSubjectActive.mockResolvedValue({ ...subject, status: "inactive" });

    render(<SubjectsPage />);
    await user.click(await screen.findByRole("button", { name: "Deactivate" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText("Deactivate this subject?")).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: "Deactivate" }));

    await waitFor(() =>
      expect(classes.setSubjectActive).toHaveBeenCalledWith(
        "alpha-tuition",
        subject.public_id,
        false,
      ),
    );
  });
});

describe("Classes list", () => {
  it("shows owners every class with a create action", async () => {
    setLocation("/t/alpha-tuition/owner/classes", "", { workspace: "owner" });
    classes.listClasses.mockResolvedValue({
      classes: [makeClass({ name: "Grade 10 Maths", tutor: null })],
      pagination: pagination(1),
    });

    render(<ClassesRoute />);

    const table = await screen.findByRole("table");
    expect(within(table).getByRole("link", { name: "Grade 10 Maths" })).toBeInTheDocument();
    expect(within(table).getByText("No tutor assigned")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "New class" })).toBeInTheDocument();
  });

  it("shows tutors their assigned classes without management controls", async () => {
    setLocation("/t/alpha-tuition/tutor/classes", "", { workspace: "tutor" });
    classes.listClasses.mockResolvedValue({ classes: [makeClass()], pagination: pagination(1) });

    render(<ClassesRoute />, makeContext(["tutor"]));

    expect(await screen.findByRole("heading", { name: "My classes" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "New class" })).not.toBeInTheDocument();
    expect(classes.listSubjects).not.toHaveBeenCalled();
  });

  it("validates the class form before saving", async () => {
    const user = userEvent.setup();
    setLocation("/t/alpha-tuition/owner/classes", "", { workspace: "owner" });
    const subject = makeSubject({ code: "MATH", name: "Mathematics" });
    classes.listClasses.mockResolvedValue({ classes: [], pagination: pagination(0) });
    classes.listSubjects.mockResolvedValue({ subjects: [subject], pagination: pagination(1) });
    users.listTenantUsers.mockResolvedValue({
      users: [makeTenantUser({ name: "Bimal Tutor" })],
      pagination: pagination(1),
    });
    classes.saveClass.mockResolvedValue(makeClass());

    render(<ClassesRoute />);
    await user.click(await screen.findByRole("button", { name: "New class" }));
    const dialog = await screen.findByRole("dialog");

    await user.click(within(dialog).getByRole("button", { name: "Save" }));
    expect(await within(dialog).findByText("Choose a subject.")).toBeInTheDocument();

    await user.selectOptions(within(dialog).getByLabelText("Subject"), subject.public_id);
    await user.type(within(dialog).getByLabelText("Class code"), "G10-M");
    await user.type(within(dialog).getByLabelText("Class name"), "Grade 10 Maths");
    const year = within(dialog).getByLabelText("Academic year");
    await user.clear(year);
    await user.type(year, "1999");
    await user.click(within(dialog).getByRole("button", { name: "Save" }));
    expect(
      await within(dialog).findByText("Enter a year between 2000 and 2100."),
    ).toBeInTheDocument();

    await user.clear(year);
    await user.type(year, "2027");
    await user.selectOptions(
      within(dialog).getByLabelText("Tutor"),
      within(dialog).getByRole("option", { name: "Bimal Tutor" }),
    );
    await user.click(within(dialog).getByRole("button", { name: "Save" }));

    await waitFor(() =>
      expect(classes.saveClass).toHaveBeenCalledWith(
        "alpha-tuition",
        null,
        expect.objectContaining({ code: "G10-M", academic_year: 2027 }),
      ),
    );
    expect(classes.saveClass.mock.calls[0]?.[2].tutor_membership_id).toMatch(/^01KC/);
  });
});

describe("Class detail", () => {
  const klass = makeClass({ name: "Grade 10 Maths", active_student_count: 1 });
  const student = makeStudent({ name: "Nimal Perera" });

  beforeEach(() => {
    setLocation(`/t/alpha-tuition/owner/classes/${klass.public_id}`, "", {
      workspace: "owner",
      classId: klass.public_id,
    });
    classes.getClass.mockResolvedValue(klass);
    classes.getRoster.mockResolvedValue({
      entries: [makeRosterEntry(student)],
      pagination: pagination(1),
    });
  });

  it("shows the roster and ends an enrollment with confirmation", async () => {
    const user = userEvent.setup();
    classes.endEnrollment.mockResolvedValue({ ...klass, active_student_count: 0 });

    render(<ClassDetailPage />);
    expect(await screen.findByRole("link", { name: "Nimal Perera" })).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "End enrollment" }));
    const dialog = await screen.findByRole("dialog");
    await user.click(within(dialog).getByRole("button", { name: "End enrollment" }));

    await waitFor(() =>
      expect(classes.endEnrollment).toHaveBeenCalledWith(
        "alpha-tuition",
        klass.public_id,
        student.public_id,
        "",
      ),
    );
  });

  it("assigns a tutor from active tutors", async () => {
    const user = userEvent.setup();
    const tutor = makeTenantUser({ name: "Kamala Tutor" });
    users.listTenantUsers.mockResolvedValue({ users: [tutor], pagination: pagination(1) });
    classes.setClassTutor.mockResolvedValue({
      ...klass,
      tutor: {
        membership_public_id: tutor.membership_public_id,
        name: "Kamala Tutor",
        eligible: true,
      },
    });

    render(<ClassDetailPage />);
    await screen.findByRole("option", { name: "Kamala Tutor" });
    await user.selectOptions(screen.getByLabelText("Tutor"), tutor.membership_public_id);
    await user.click(screen.getByRole("button", { name: "Assign" }));

    await waitFor(() =>
      expect(classes.setClassTutor).toHaveBeenCalledWith(
        "alpha-tuition",
        klass.public_id,
        tutor.membership_public_id,
      ),
    );
    expect(users.listTenantUsers).toHaveBeenCalledWith(
      "alpha-tuition",
      { search: "", role: "tutor", status: "active", page: 1 },
      20,
      expect.anything(),
    );
  });

  it("enrolls selected students across pages", async () => {
    const user = userEvent.setup();
    const first = makeStudent({ name: "Amali" });
    const second = makeStudent({ name: "Bandara" });
    students.listStudents.mockImplementation(async (_slug, filters) => ({
      students: filters.page === 1 ? [first] : [second],
      pagination: pagination(2, filters.page, 1),
    }));
    classes.enrollStudents.mockResolvedValue({
      enrolled_count: 2,
      already_enrolled_count: 0,
      class: { ...klass, active_student_count: 3 },
    });

    render(<ClassDetailPage />);
    await user.click(await screen.findByRole("button", { name: "Enroll students" }));
    const dialog = await screen.findByRole("dialog");

    await user.click(await within(dialog).findByRole("checkbox", { name: /Amali/ }));
    await user.click(within(dialog).getByRole("button", { name: "Next page" }));
    await user.click(await within(dialog).findByRole("checkbox", { name: /Bandara/ }));
    expect(within(dialog).getByText("2 selected")).toBeInTheDocument();

    await user.click(within(dialog).getByRole("button", { name: "Enroll 2" }));

    await waitFor(() =>
      expect(classes.enrollStudents).toHaveBeenCalledWith("alpha-tuition", klass.public_id, [
        first.public_id,
        second.public_id,
      ]),
    );
    expect(students.listStudents).toHaveBeenCalledWith(
      "alpha-tuition",
      expect.objectContaining({ status: "active", notInClassId: klass.public_id }),
      20,
      expect.anything(),
    );
  });

  it("explains ineligible enrollments", async () => {
    const user = userEvent.setup();
    students.listStudents.mockResolvedValue({
      students: [makeStudent({ name: "Amali" })],
      pagination: pagination(1),
    });
    classes.enrollStudents.mockRejectedValue(
      new ApiError("No", { code: "STUDENTS_NOT_ELIGIBLE", status: 422 }),
    );

    render(<ClassDetailPage />);
    await user.click(await screen.findByRole("button", { name: "Enroll students" }));
    const dialog = await screen.findByRole("dialog");
    await user.click(await within(dialog).findByRole("checkbox", { name: /Amali/ }));
    await user.click(within(dialog).getByRole("button", { name: "Enroll 1" }));

    expect(await within(dialog).findByRole("alert")).toHaveTextContent(/cannot be enrolled/);
  });

  it("is read-only for the assigned tutor", async () => {
    setLocation(`/t/alpha-tuition/tutor/classes/${klass.public_id}`, "", {
      workspace: "tutor",
      classId: klass.public_id,
    });

    render(<ClassDetailPage />, makeContext(["tutor"]));

    expect(await screen.findByRole("link", { name: "Nimal Perera" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Enroll students" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "End enrollment" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Assign" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Edit class" })).not.toBeInTheDocument();
    expect(users.listTenantUsers).not.toHaveBeenCalled();
  });

  it("treats unassigned or foreign classes as not found", async () => {
    classes.getClass.mockRejectedValue(
      new ApiError("Not found", { code: "NOT_FOUND", status: 404 }),
    );

    render(<ClassDetailPage />);

    expect(await screen.findByRole("link", { name: "Back to classes" })).toBeInTheDocument();
    expect(classes.getRoster).not.toHaveBeenCalled();
  });
});

describe("Student classes", () => {
  it("shows the student's own classes in Sinhala", async () => {
    setTestLocale("si");
    setLocation("/t/alpha-tuition/student/classes", "", { workspace: "student" });
    classes.getMyClasses.mockResolvedValue({
      student: { student_code: "STU-000001", name: "Nimal", status: "active" },
      enrollments: [
        {
          class: {
            ...makeClass({ name: "Grade 10 Maths" }),
            tutor: { membership_public_id: null, name: "Bimal" },
          },
          status: "active",
          enrolled_at: "2027-01-10T00:00:00+00:00",
          ended_at: null,
        },
      ],
    });

    render(<ClassesRoute />, makeContext(["student"]));

    expect(await screen.findByRole("heading", { name: "Grade 10 Maths" })).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "මගේ පන්ති" })).toBeInTheDocument();
    expect(screen.getByText("Bimal")).toBeInTheDocument();
    expect(classes.listClasses).not.toHaveBeenCalled();
  });

  it("shows an empty state", async () => {
    setLocation("/t/alpha-tuition/student/classes", "", { workspace: "student" });
    classes.getMyClasses.mockResolvedValue({
      student: { student_code: "STU-000001", name: "Nimal", status: "active" },
      enrollments: [],
    });

    render(<ClassesRoute />, makeContext(["student"]));

    expect(await screen.findByText("No classes yet")).toBeInTheDocument();
  });
});
