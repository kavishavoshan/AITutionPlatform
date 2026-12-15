import { TENANTS, mockEnvelope, mockError, type MockBackend, type MockUser } from "./mock-backend";

/**
 * MOCKED student, subject and class endpoints (AIT-021/022) for browser
 * tests. In-memory state for alpha-tuition only, following the documented
 * contracts. It is not Laravel and proves no backend behaviour; the real
 * rules are covered by backend feature tests and the real-backend specs.
 */

interface MockStudent {
  public_id: string;
  student_code: string;
  name: string;
  email: string;
  status: "active" | "inactive";
  credentials_issued: boolean;
  user?: MockUser;
}

interface MockSubject {
  public_id: string;
  code: string;
  name: string;
  description: string | null;
  status: "active" | "inactive";
}

interface MockClass {
  public_id: string;
  code: string;
  name: string;
  academic_year: number;
  grade_level: string | null;
  description: string | null;
  status: "active" | "inactive";
  subject: MockSubject;
  tutor: { membership_public_id: string; name: string; user: MockUser } | null;
}

interface MockEnrollment {
  classroom: MockClass;
  student: MockStudent;
  status: "active" | "ended";
  enrolled_at: string;
  ended_at: string | null;
}

let counter = 0;
const nextId = (prefix: string) => {
  counter += 1;
  return `${prefix}${String(counter).padStart(26 - prefix.length, "0")}`;
};

const NOW = "2027-01-10T00:00:00+00:00";

function rolesIn(user: MockUser): string[] {
  return user.tenants.find((tenant) => tenant.slug === TENANTS.alpha.slug)?.roles ?? [];
}

function paginated(items: unknown[]) {
  return {
    ...mockEnvelope(items),
    meta: {
      pagination: {
        current_page: 1,
        per_page: 20,
        total: items.length,
        last_page: 1,
        from: items.length ? 1 : null,
        to: items.length || null,
        has_more_pages: false,
      },
    },
  };
}

export interface AcademicMockState {
  students: MockStudent[];
  subjects: MockSubject[];
  classes: MockClass[];
  enrollments: MockEnrollment[];
}

export function installAcademicMock(backend: MockBackend): AcademicMockState {
  const state: AcademicMockState = { students: [], subjects: [], classes: [], enrollments: [] };

  // The seeded student account (USERS.student) has a student record.
  const seeded = backend.users.find((user) => rolesIn(user).includes("student"));
  if (seeded) {
    state.students.push({
      public_id: nextId("01KCE2ESTV"),
      student_code: "STU-000001",
      name: seeded.name,
      email: seeded.email,
      status: "active",
      credentials_issued: true,
      user: seeded,
    });
  }

  const activeCount = (classroom: MockClass) =>
    state.enrollments.filter((e) => e.classroom === classroom && e.status === "active").length;

  const presentStudent = (student: MockStudent, full: boolean) => ({
    public_id: student.public_id,
    student_code: student.student_code,
    name: student.name,
    status: student.status,
    academic_level: null,
    admitted_on: "2027-01-05",
    active_class_count: state.enrollments.filter(
      (e) => e.student === student && e.status === "active",
    ).length,
    visibility: full ? "full" : "limited",
    email: full ? student.email : null,
    contact_phone: null,
    guardian_contact: null,
    membership_public_id: full ? student.public_id : null,
    membership_status: full ? (student.status === "active" ? "active" : "disabled") : null,
    account_status: full ? "active" : null,
    credentials_issued: full ? student.credentials_issued : null,
    password_change_pending: full ? true : null,
    registered_at: NOW,
    deactivated_at: null,
  });

  const subjectSummary = (subject: MockSubject) => ({
    public_id: subject.public_id,
    code: subject.code,
    name: subject.name,
    status: subject.status,
  });

  const presentSubject = (subject: MockSubject) => ({
    ...subjectSummary(subject),
    description: subject.description,
    class_count: state.classes.filter((c) => c.subject === subject).length,
    created_at: NOW,
    updated_at: NOW,
  });

  const classSummary = (classroom: MockClass, tutorId = true) => ({
    public_id: classroom.public_id,
    code: classroom.code,
    name: classroom.name,
    academic_year: classroom.academic_year,
    grade_level: classroom.grade_level,
    status: classroom.status,
    subject: subjectSummary(classroom.subject),
    tutor: classroom.tutor
      ? {
          membership_public_id: tutorId ? classroom.tutor.membership_public_id : null,
          name: classroom.tutor.name,
        }
      : null,
  });

  const presentClass = (classroom: MockClass) => ({
    ...classSummary(classroom),
    description: classroom.description,
    active_student_count: activeCount(classroom),
    created_at: NOW,
    updated_at: NOW,
  });

  backend.extensions.push(async ({ backend: b, route, request, path, method, user }) => {
    const match = path.match(
      /^\/tenants\/alpha-tuition\/(students|subjects|classes|my)(?:\/(.*))?$/,
    );
    if (!match) {
      return false;
    }

    const send = async (status: number, body: unknown) => {
      await b.json(route, request, status, body);
      return true;
    };

    if (user.mustChangePassword) {
      return send(403, mockError("PASSWORD_CHANGE_REQUIRED", "Change your password."));
    }

    const roles = rolesIn(user);
    const owner = roles.includes("tenant_owner");
    const tutor = roles.includes("tutor");
    const studentRole = roles.includes("student");
    const [, resource, rest = ""] = match;
    const segments = rest === "" ? [] : rest.split("/");
    const visibleClasses = state.classes.filter((c) => owner || c.tutor?.user === user);
    const body = () =>
      request.postData() ? (request.postDataJSON() as Record<string, unknown>) : {};

    if (resource === "my") {
      if (!studentRole || segments[0] !== "classes")
        return send(403, mockError("FORBIDDEN", "Access denied."));
      const me = state.students.find((s) => s.user === user);
      if (!me) return send(404, mockError("NOT_FOUND", "Resource not found."));
      return send(
        200,
        mockEnvelope({
          student: { student_code: me.student_code, name: me.name, status: me.status },
          enrollments: state.enrollments
            .filter((e) => e.student === me)
            .map((e) => ({
              class: classSummary(e.classroom, false),
              status: e.status,
              enrolled_at: e.enrolled_at,
              ended_at: e.ended_at,
            })),
        }),
      );
    }

    if (!owner && !tutor) {
      return send(403, mockError("FORBIDDEN", "Access denied."));
    }

    const mutation = method !== "GET";
    if (mutation && !owner) {
      return send(403, mockError("FORBIDDEN", "Access denied."));
    }

    if (resource === "subjects") {
      if (method === "GET" && segments.length === 0) {
        return send(200, paginated(state.subjects.map(presentSubject)));
      }
      if (method === "POST" && segments.length === 0) {
        const input = body();
        const subject: MockSubject = {
          public_id: nextId("01KCE2ESVB"),
          code: String(input.code).toUpperCase(),
          name: String(input.name),
          description: (input.description as string | null) ?? null,
          status: "active",
        };
        state.subjects.push(subject);
        return send(201, mockEnvelope(presentSubject(subject)));
      }
    }

    if (resource === "classes") {
      if (method === "GET" && segments.length === 0) {
        return send(200, paginated(visibleClasses.map(presentClass)));
      }
      if (method === "POST" && segments.length === 0) {
        const input = body();
        const subject = state.subjects.find((s) => s.public_id === input.subject_id);
        if (!subject) return send(422, mockError("SUBJECT_INACTIVE", "Choose an active subject."));
        const classroom: MockClass = {
          public_id: nextId("01KCE2EKA5"),
          code: String(input.code).toUpperCase(),
          name: String(input.name),
          academic_year: Number(input.academic_year),
          grade_level: (input.grade_level as string | null) ?? null,
          description: (input.description as string | null) ?? null,
          status: "active",
          subject,
          tutor: null,
        };
        state.classes.push(classroom);
        return send(201, mockEnvelope(presentClass(classroom)));
      }

      const classroom = visibleClasses.find((c) => c.public_id === segments[0]);
      if (!classroom) return send(404, mockError("NOT_FOUND", "Resource not found."));

      if (method === "GET" && segments.length === 1)
        return send(200, mockEnvelope(presentClass(classroom)));

      if (segments[1] === "students" && method === "GET") {
        const status = new URL(request.url()).searchParams.get("status");
        return send(
          200,
          paginated(
            state.enrollments
              .filter((e) => e.classroom === classroom && (!status || e.status === status))
              .map((e) => ({
                student: {
                  public_id: e.student.public_id,
                  student_code: e.student.student_code,
                  name: e.student.name,
                  status: e.student.status,
                },
                status: e.status,
                enrolled_at: e.enrolled_at,
                ended_at: e.ended_at,
              })),
          ),
        );
      }

      if (segments[1] === "students" && method === "POST" && segments.length === 2) {
        const ids = (body().student_ids as string[]) ?? [];
        let enrolled = 0;
        for (const id of ids) {
          const student = state.students.find((s) => s.public_id === id);
          if (!student) continue;
          if (
            state.enrollments.some(
              (e) => e.classroom === classroom && e.student === student && e.status === "active",
            )
          )
            continue;
          state.enrollments.push({
            classroom,
            student,
            status: "active",
            enrolled_at: NOW,
            ended_at: null,
          });
          enrolled += 1;
        }
        return send(
          200,
          mockEnvelope({
            enrolled_count: enrolled,
            already_enrolled_count: ids.length - enrolled,
            class: presentClass(classroom),
          }),
        );
      }
    }

    if (resource === "students") {
      const visibleStudents = state.students.filter(
        (s) =>
          owner ||
          state.enrollments.some(
            (e) => e.student === s && e.status === "active" && e.classroom.tutor?.user === user,
          ),
      );

      if (method === "GET" && segments.length === 0) {
        const params = new URL(request.url()).searchParams;
        const notIn = params.get("not_in_class");
        const status = params.get("status");
        const list = visibleStudents.filter(
          (s) =>
            (!status || s.status === status) &&
            (!notIn ||
              !state.enrollments.some(
                (e) => e.student === s && e.classroom.public_id === notIn && e.status === "active",
              )),
        );
        return send(200, paginated(list.map((s) => presentStudent(s, owner))));
      }

      if (method === "POST" && segments.length === 0) {
        const input = body();
        const student: MockStudent = {
          public_id: nextId("01KCE2ESTV"),
          student_code: `STU-${String(state.students.length + 1).padStart(6, "0")}`,
          name: String(input.name),
          email: String(input.email),
          status: "active",
          credentials_issued: true,
        };
        state.students.push(student);
        return send(
          201,
          mockEnvelope({
            student: presentStudent(student, true),
            temporary_password: "Mock-Temporary-Password-42",
          }),
        );
      }

      if (segments[0] === "import") {
        return send(403, mockError("FORBIDDEN", "Not available in this mock."));
      }

      const student = visibleStudents.find((s) => s.public_id === segments[0]);
      if (!student) return send(404, mockError("NOT_FOUND", "Resource not found."));

      if (method === "GET" && segments.length === 1)
        return send(200, mockEnvelope(presentStudent(student, owner)));
      if (method === "GET" && segments[1] === "classes") {
        return send(
          200,
          mockEnvelope(
            state.enrollments
              .filter((e) => e.student === student && (owner || e.classroom.tutor?.user === user))
              .map((e) => ({
                class: classSummary(e.classroom),
                status: e.status,
                enrolled_at: e.enrolled_at,
                ended_at: e.ended_at,
              })),
          ),
        );
      }
    }

    return send(404, mockError("NOT_FOUND", "Resource not found."));
  });

  return state;
}
