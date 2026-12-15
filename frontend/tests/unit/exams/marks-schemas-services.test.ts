import { beforeEach, describe, expect, it, vi } from "vitest";

import { createExamFormSchema, examDetailSchema, questionsFormSchema } from "@/lib/exams/schemas";
import { apiClient } from "@/lib/api-client";
import {
  compareMarks,
  fromThousandths,
  isMark,
  isPositiveMark,
  sumMarks,
  toThousandths,
} from "@/lib/marks";
import {
  fetchExamFile,
  saveQuestions,
  saveScheme,
  uploadExamFile,
} from "@/services/tenant/exams-service";

import { successEnvelope } from "../../helpers/auth-fixtures";
import { EXAM_ID, Q1, makeExam, makeFile, makeScheme } from "../../helpers/exam-fixtures";

vi.mock("@/lib/api-client", () => ({
  apiClient: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

const http = vi.mocked(apiClient);

beforeEach(() => vi.resetAllMocks());

describe("Exact marks", () => {
  it("adds decimals without floating-point error", () => {
    // 0.1 + 0.2 is 0.30000000000000004 in floating point.
    expect(sumMarks(["0.1", "0.2"])).toBe("0.3");
    expect(sumMarks(["1.125", "2.875", "0.5"])).toBe("4.5");
    expect(toThousandths("12.05")).toBe(12050);
    expect(fromThousandths(12050)).toBe("12.05");
    expect(compareMarks("2", "2.000")).toBe(0);
  });

  it("rejects values that would need rounding", () => {
    for (const value of ["1.2345", "-1", "1e2", "", "01", ".5", "1,5"])
      expect(isMark(value)).toBe(false);
    expect(isPositiveMark("0")).toBe(false);
    expect(isPositiveMark("0.001")).toBe(true);
  });
});

describe("Examination schemas", () => {
  it("validates creation input and schedules", () => {
    const valid = {
      class_id: "01KCKA5500000000000000001A",
      title: "Term test",
      description: "",
      instructions: "",
      maximum_marks: "50",
      opens_at_local: "2027-02-01T08:00",
      closes_at_local: "2027-02-01T10:00",
    };
    expect(createExamFormSchema.safeParse(valid).success).toBe(true);
    expect(createExamFormSchema.safeParse({ ...valid, maximum_marks: "0" }).success).toBe(false);
    expect(createExamFormSchema.safeParse({ ...valid, maximum_marks: "1.2345" }).success).toBe(
      false,
    );
    expect(
      createExamFormSchema.safeParse({ ...valid, closes_at_local: "2027-02-01T07:00" }).success,
    ).toBe(false);
  });

  it("rejects duplicate and malformed question codes", () => {
    const row = {
      public_id: null,
      question_code: "1(a)",
      question_text: "",
      instructions: "",
      maximum_marks: "1",
    };
    expect(
      questionsFormSchema.safeParse({ questions: [row, { ...row, question_code: "1(b)" }] })
        .success,
    ).toBe(true);
    expect(
      questionsFormSchema.safeParse({ questions: [row, { ...row, question_code: "1(A)" }] })
        .success,
    ).toBe(false);
    expect(
      questionsFormSchema.safeParse({ questions: [{ ...row, question_code: "1 a" }] }).success,
    ).toBe(false);
  });

  it("rejects responses with unexpected shapes", () => {
    expect(examDetailSchema.parse(makeExam()).current_version.questions).toHaveLength(2);
    expect(() => examDetailSchema.parse({ ...makeExam(), status: "deleted" })).toThrow();
    expect(() => examDetailSchema.parse(makeExam({}, { maximum_marks: "4.0001" }))).toThrow();
  });
});

describe("Examination services", () => {
  it("keeps question identities and sends nulls for blank text", async () => {
    http.put.mockResolvedValue({ data: successEnvelope(makeExam()) });

    await saveQuestions("alpha-tuition", EXAM_ID, {
      questions: [
        {
          public_id: Q1,
          question_code: "1",
          question_text: "",
          instructions: "",
          maximum_marks: "2",
        },
        {
          public_id: null,
          question_code: "2",
          question_text: "New",
          instructions: "",
          maximum_marks: "2",
        },
      ],
    });

    expect(http.put).toHaveBeenCalledWith(`/tenants/alpha-tuition/exams/${EXAM_ID}/questions`, {
      questions: [
        {
          public_id: Q1,
          question_code: "1",
          question_text: null,
          instructions: null,
          maximum_marks: "2",
        },
        { question_code: "2", question_text: "New", instructions: null, maximum_marks: "2" },
      ],
    });
  });

  it("uploads with progress and fetches files as in-memory blobs", async () => {
    http.post.mockImplementation(async (_url, _body, config) => {
      config?.onUploadProgress?.({ loaded: 50, total: 100, bytes: 50, lengthComputable: true });
      return { data: successEnvelope(makeFile()) };
    });
    const progress = vi.fn();
    const file = new File(["%PDF-1.4"], "answers.pdf", { type: "application/pdf" });

    await uploadExamFile("alpha-tuition", EXAM_ID, "model_answer", file, progress);

    const [url, body] = http.post.mock.calls[0]!;
    expect(url).toBe(`/tenants/alpha-tuition/exams/${EXAM_ID}/files`);
    expect((body as FormData).get("purpose")).toBe("model_answer");
    expect(progress).toHaveBeenCalledWith(50);

    const blob = new Blob(["%PDF"]);
    http.get.mockResolvedValue({ data: blob });
    await expect(
      fetchExamFile("alpha-tuition", EXAM_ID, "01KCF11E000000000000000001", true),
    ).resolves.toBe(blob);
    expect(http.get).toHaveBeenCalledWith(
      `/tenants/alpha-tuition/exams/${EXAM_ID}/files/01KCF11E000000000000000001`,
      expect.objectContaining({ params: { disposition: "inline" }, responseType: "blob" }),
    );
  });

  it("saves schemes with the loaded lock version and trimmed lists", async () => {
    http.put.mockResolvedValue({ data: successEnvelope(makeScheme()) });

    await saveScheme("alpha-tuition", EXAM_ID, "01KCSCHEME0000000000000001", 3, [
      {
        question_id: Q1,
        canonical_answer: " පරිසර හිතකාමී ",
        accepted_alternatives: ["සොබාදහමට හිතකර", " "],
        allowed_marks: ["0", "2"],
        required_concepts: [],
        semantic_instructions: "",
        incorrect_guidance: "",
        explanation: "",
        tutor_notes: "",
        criteria: [],
      },
    ]);

    const body = http.put.mock.calls[0]![1] as {
      lock_version: number;
      answers: Record<string, unknown>[];
    };
    expect(body.lock_version).toBe(3);
    expect(body.answers[0]).toMatchObject({
      canonical_answer: "පරිසර හිතකාමී",
      accepted_alternatives: ["සොබාදහමට හිතකර"],
      semantic_instructions: null,
    });
  });
});
