import type {
  AnswerFile,
  RosterMeta,
  RosterRow,
  StaffSubmission,
  StudentExamDetail,
  Submission,
} from "@/types/submissions";

import { makeClass } from "./academic-fixtures";

export const S_EXAM = "01KCEXAM000000000000000001";
export const SUB_ID = "01KCSVBM1SS10N000000000001";
export const STUDENT_ID = "01KCSTVDENT000000000000001";

const window = {
  timezone: "Asia/Colombo",
  opens_at: "2027-01-05T03:00:00+00:00",
  closes_at: "2027-01-07T03:00:00+00:00",
  effective_close_at: "2027-01-07T03:00:00+00:00",
  finalize_until: "2027-01-07T03:30:00+00:00",
  opens_at_local: "2027-01-05T08:30",
  closes_at_local: "2027-01-07T08:30",
  availability: "open" as const,
  server_time: "2027-01-06T03:00:00+00:00",
};

export function makeStudentExam(overrides: Partial<StudentExamDetail> = {}): StudentExamDetail {
  return {
    public_id: S_EXAM,
    title: "Grade 10 Science Term Test",
    status: "published",
    class: makeClass({ name: "Grade 10 Science" }),
    maximum_marks: "4",
    ...window,
    my_submission: null,
    instructions: "Answer all questions.",
    questions: [
      {
        public_id: "01KCQVEST10N00000000000001",
        question_code: "1",
        question_text: "පරිසරය",
        maximum_marks: "2",
      },
    ],
    question_papers: [
      {
        public_id: "01KCF11E000000000000000009",
        original_name: "paper.pdf",
        mime: "application/pdf",
        size_bytes: 2048,
        page_count: 2,
      },
    ],
    requirements: {
      allowed_mime_types: ["application/pdf", "image/jpeg", "image/png"],
      max_file_size_mb: 10,
      max_pages_per_file: 10,
      max_files: 20,
      max_total_mb: 20,
      max_pages: 10,
      finalize_grace_minutes: 30,
    },
    attempts: { allowed: 1, used: 0 },
    enrolled: true,
    can_start: true,
    submissions: [],
    ...overrides,
  };
}

export function makeAnswerFile(overrides: Partial<AnswerFile> = {}): AnswerFile {
  return {
    public_id: "01KCF11E000000000000000001",
    display_order: 1,
    original_name: "page-1.jpg",
    mime: "image/jpeg",
    size_bytes: 4096,
    page_count: 1,
    status: "ready",
    scan_status: "clean",
    rejection_code: null,
    usable: true,
    uploaded_at: "2027-01-06T02:00:00+00:00",
    ...overrides,
  };
}

export function makeSubmission(overrides: Partial<Submission> = {}): Submission {
  return {
    public_id: SUB_ID,
    exam: { public_id: S_EXAM, title: "Grade 10 Science Term Test", status: "published" },
    attempt_no: 1,
    status: "draft",
    phase: "ready",
    lock_version: 4,
    submitted_at: null,
    submitted_in_grace: false,
    file_count: 2,
    page_count: 2,
    total_bytes: 8192,
    manifest_hash: null,
    files: [
      makeAnswerFile(),
      makeAnswerFile({
        public_id: "01KCF11E000000000000000002",
        display_order: 2,
        original_name: "page-2.jpg",
      }),
    ],
    schedule: window,
    created_at: "2027-01-06T01:00:00+00:00",
    ...overrides,
  };
}

export function makeStaffSubmission(overrides: Partial<StaffSubmission> = {}): StaffSubmission {
  return {
    ...makeSubmission({
      status: "submitted",
      phase: "submitted",
      submitted_at: "2027-01-06T04:00:00+00:00",
      manifest_hash: "a".repeat(64),
    }),
    student: { public_id: STUDENT_ID, student_code: "STU-0001", display_name: "Nimal Perera" },
    exam_version_no: 1,
    marking_scheme: "01KCSCHEME0000000000000001",
    rubric_hash: "b".repeat(64),
    pages: [
      { page_number: 1, file_public_id: "01KCF11E000000000000000001", source_page_number: 1 },
      { page_number: 2, file_public_id: "01KCF11E000000000000000002", source_page_number: 1 },
    ],
    ...overrides,
  };
}

export function makeRosterRow(overrides: Partial<RosterRow> = {}): RosterRow {
  return {
    student: { public_id: STUDENT_ID, student_code: "STU-0001", display_name: "Nimal Perera" },
    enrolled: true,
    state: "submitted",
    attempts_allowed: 1,
    attempts_used: 1,
    latest: {
      public_id: SUB_ID,
      attempt_no: 1,
      status: "submitted",
      submitted_at: "2027-01-06T04:00:00+00:00",
      submitted_in_grace: false,
      file_count: 2,
      page_count: 2,
    },
    draft_files: null,
    ...overrides,
  };
}

export const rosterMeta: RosterMeta = {
  counts: { enrolled: 2, submitted: 1, outstanding: 1, in_progress: 0 },
  exam: { ...window, public_id: S_EXAM, title: "Grade 10 Science Term Test", status: "published" },
};
