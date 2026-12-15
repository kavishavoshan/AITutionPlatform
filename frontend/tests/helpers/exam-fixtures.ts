import type { ExamDetail, ExamFile, SchemeDetail } from "@/types/exams";

import { makeClass } from "./academic-fixtures";

export const EXAM_ID = "01KCEXAM000000000000000001";
export const SCHEME_ID = "01KCSCHEME0000000000000001";
export const Q1 = "01KCQVEST10N00000000000001";
export const Q2 = "01KCQVEST10N00000000000002";

export function makeFile(overrides: Partial<ExamFile> = {}): ExamFile {
  return {
    public_id: "01KCF11E000000000000000001",
    purpose: "model_answer",
    original_name: "model-answer.pdf",
    mime: "application/pdf",
    size_bytes: 2048,
    page_count: 2,
    sha256: "a".repeat(64),
    status: "ready",
    validation_status: "passed",
    scan_status: "clean",
    scanner: "clamav",
    rejection_code: null,
    usable: true,
    inspected_at: "2027-01-05T00:00:01+00:00",
    uploaded_at: "2027-01-05T00:00:00+00:00",
    ...overrides,
  };
}

export function makeExam(
  overrides: Partial<ExamDetail> = {},
  version: Partial<ExamDetail["current_version"]> = {},
): ExamDetail {
  return {
    public_id: EXAM_ID,
    title: "Grade 10 Science Term Test",
    status: "draft",
    class: makeClass({ name: "Grade 10 Science" }),
    version_no: 1,
    maximum_marks: "4",
    timezone: "Asia/Colombo",
    opens_at: null,
    closes_at: null,
    opens_at_local: null,
    closes_at_local: null,
    created_at: "2027-01-05T00:00:00+00:00",
    description: null,
    ready_at: null,
    published_at: null,
    closed_at: null,
    archived_at: null,
    current_version: {
      public_id: "01KCVERS10N000000000000001",
      version_no: 1,
      instructions: null,
      maximum_marks: "4",
      question_total: "4",
      frozen_at: null,
      editable: true,
      questions: [
        {
          public_id: Q1,
          question_code: "1",
          display_order: 1,
          question_text: "පරිසර හිතකාමී",
          instructions: null,
          maximum_marks: "2",
        },
        {
          public_id: Q2,
          question_code: "2",
          display_order: 2,
          question_text: null,
          instructions: null,
          maximum_marks: "2",
        },
      ],
      files: [
        makeFile({
          purpose: "question_paper",
          public_id: "01KCF11E000000000000000002",
          original_name: "paper.pdf",
        }),
        makeFile(),
      ],
      selected_marking_scheme: null,
      ...version,
    },
    versions: [
      { public_id: "01KCVERS10N000000000000001", version_no: 1, frozen_at: null, current: true },
    ],
    readiness: [
      { code: "QUESTIONS_PRESENT", passed: true, message: "Add at least one question." },
      {
        code: "MARKING_SCHEME_APPROVED",
        passed: false,
        message: "Approve a complete marking scheme for this version.",
      },
    ],
    ...overrides,
  };
}

export function makeScheme(overrides: Partial<SchemeDetail> = {}): SchemeDetail {
  const exam = makeExam();

  return {
    public_id: SCHEME_ID,
    version_no: 1,
    exam_version_no: 1,
    exam_version_current: true,
    status: "draft",
    source: "manual",
    ai_provider: null,
    selected: false,
    lock_version: 3,
    approved_at: null,
    content_hash: null,
    created_at: "2027-01-05T00:00:00+00:00",
    editable: true,
    exam_maximum_marks: "4",
    questions: [
      {
        question: exam.current_version.questions[0]!,
        answer: {
          canonical_answer: "පරිසර හිතකාමී",
          accepted_alternatives: ["සොබාදහමට හිතකර"],
          allowed_marks: ["0", "2"],
          required_concepts: [],
          semantic_instructions: null,
          incorrect_guidance: null,
          explanation: null,
          tutor_notes: null,
          ai_suggested: true,
          ai_flags: ["Handwriting unclear"],
          criteria: [],
        },
      },
      { question: exam.current_version.questions[1]!, answer: null },
    ],
    issues: [
      {
        question_code: "2",
        field: "canonical_answer",
        code: "MISSING_ANSWER",
        message: "Question 2 has no model answer.",
      },
    ],
    ...overrides,
  };
}
