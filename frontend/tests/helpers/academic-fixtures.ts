import type { Classroom, RosterEntry, Student, Subject } from "@/types/academics";

let sequence = 0;

function next(): string {
  sequence += 1;
  return String(sequence).padStart(2, "0");
}

export function makeStudent(overrides: Partial<Student> = {}): Student {
  const suffix = next();

  return {
    public_id: `01KCSTVDENT0000000000000${suffix}`,
    student_code: `STU-0000${suffix}`,
    name: `Student ${suffix}`,
    status: "active",
    academic_level: "Grade 10",
    admitted_on: "2027-01-05",
    active_class_count: 1,
    visibility: "full",
    email: `student${suffix}@example.test`,
    contact_phone: null,
    guardian_contact: null,
    membership_public_id: `01KCMEMBERS0000000000000${suffix}`,
    membership_status: "active",
    account_status: "active",
    credentials_issued: true,
    password_change_pending: true,
    registered_at: "2027-01-05T00:00:00+00:00",
    deactivated_at: null,
    ...overrides,
  };
}

/** The limited view tutors receive. */
export function makeLimitedStudent(overrides: Partial<Student> = {}): Student {
  return makeStudent({
    visibility: "limited",
    email: null,
    contact_phone: null,
    guardian_contact: null,
    membership_public_id: null,
    membership_status: null,
    account_status: null,
    credentials_issued: null,
    password_change_pending: null,
    deactivated_at: null,
    ...overrides,
  });
}

export function makeSubject(overrides: Partial<Subject> = {}): Subject {
  const suffix = next();

  return {
    public_id: `01KCSVBJECT0000000000000${suffix}`,
    code: `SUB${suffix}`,
    name: `Subject ${suffix}`,
    status: "active",
    description: null,
    class_count: 0,
    created_at: "2027-01-01T00:00:00+00:00",
    updated_at: "2027-01-01T00:00:00+00:00",
    ...overrides,
  };
}

export function makeClass(overrides: Partial<Classroom> = {}): Classroom {
  const suffix = next();

  return {
    public_id: `01KCKA55000000000000000${suffix}A`,
    code: `CLS-${suffix}`,
    name: `Class ${suffix}`,
    academic_year: 2027,
    grade_level: "Grade 10",
    status: "active",
    subject: {
      public_id: `01KCSVBJECT0000000000000${suffix}`,
      code: "MATH",
      name: "Mathematics",
      status: "active",
    },
    tutor: {
      membership_public_id: "01KCMEMBERX000000000000099",
      name: "Bimal Tutor",
      eligible: true,
    },
    description: null,
    active_student_count: 0,
    created_at: "2027-01-01T00:00:00+00:00",
    updated_at: "2027-01-01T00:00:00+00:00",
    ...overrides,
  };
}

export function makeRosterEntry(
  student: Student,
  overrides: Partial<RosterEntry> = {},
): RosterEntry {
  return {
    student: {
      public_id: student.public_id,
      student_code: student.student_code,
      name: student.name,
      status: student.status,
    },
    status: "active",
    enrolled_at: "2027-01-10T00:00:00+00:00",
    ended_at: null,
    ...overrides,
  };
}
