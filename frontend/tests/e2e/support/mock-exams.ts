import { mockEnvelope, mockError, type MockBackend } from "./mock-backend";

/**
 * MOCKED examination, file and marking scheme endpoints (AIT-023..025) for
 * browser tests: a small in-memory model of the documented contracts for
 * alpha-tuition. It is not Laravel and proves no backend rule.
 */

const NOW = "2027-01-10T00:00:00+00:00";
const VERSION_ID = "01KCE2EVERS10N000000000001";
const SCHEME_ID = "01KCE2ESCHEME0000000000001";

interface MockQuestion {
  public_id: string;
  question_code: string;
  display_order: number;
  question_text: string | null;
  instructions: null;
  maximum_marks: string;
}

export function installExamMock(backend: MockBackend) {
  let counter = 0;
  const id = (prefix: string) => `${prefix}${String(++counter).padStart(26 - prefix.length, "0")}`;
  const classSummary = {
    public_id: "01KCE2EKA50000000000000099",
    code: "G10",
    name: "Grade 10 Science",
    academic_year: 2027,
    grade_level: null,
    status: "active",
    subject: {
      public_id: "01KCE2ESVB0000000000000099",
      code: "SCI",
      name: "Science",
      status: "active",
    },
    tutor: { membership_public_id: "01KCE2EMEMBERA000000000000", name: "Kamala Silva" },
  };
  const exams: Record<
    string,
    {
      public_id: string;
      title: string;
      status: string;
      maximum: string;
      questions: MockQuestion[];
      files: Record<string, unknown>[];
    }
  > = {};
  const scheme = { status: "draft", lock_version: 1, answers: [] as Record<string, unknown>[] };

  const total = (questions: MockQuestion[]) =>
    String(
      questions.reduce((sum, q) => sum + Math.round(Number(q.maximum_marks) * 1000), 0) / 1000,
    );

  const detail = (exam: (typeof exams)[string]) => ({
    public_id: exam.public_id,
    title: exam.title,
    status: exam.status,
    class: classSummary,
    version_no: 1,
    maximum_marks: exam.maximum,
    timezone: "Asia/Colombo",
    opens_at: null,
    closes_at: null,
    opens_at_local: null,
    closes_at_local: null,
    created_at: NOW,
    description: null,
    ready_at: null,
    published_at: null,
    closed_at: null,
    archived_at: null,
    current_version: {
      public_id: VERSION_ID,
      version_no: 1,
      instructions: null,
      maximum_marks: exam.maximum,
      question_total: total(exam.questions),
      frozen_at: null,
      editable: scheme.status === "draft",
      questions: exam.questions,
      files: exam.files,
      selected_marking_scheme: scheme.status === "approved" ? SCHEME_ID : null,
    },
    versions: [{ public_id: VERSION_ID, version_no: 1, frozen_at: null, current: true }],
    readiness: [
      {
        code: "QUESTIONS_PRESENT",
        passed: exam.questions.length > 0,
        message: "Add at least one question.",
      },
      {
        code: "MARKING_SCHEME_APPROVED",
        passed: scheme.status === "approved",
        message: "Approve a complete marking scheme for this version.",
      },
    ],
  });

  const schemeDetail = (exam: (typeof exams)[string]) => {
    const issues = exam.questions
      .filter((q) => !scheme.answers.some((a) => a.question_id === q.public_id))
      .map((q) => ({
        question_code: q.question_code,
        field: "canonical_answer",
        code: "MISSING_ANSWER",
        message: `Question ${q.question_code} has no model answer.`,
      }));

    return {
      public_id: SCHEME_ID,
      version_no: 1,
      exam_version_no: 1,
      exam_version_current: true,
      status: scheme.status,
      source: "manual",
      ai_provider: null,
      selected: scheme.status === "approved",
      lock_version: scheme.lock_version,
      approved_at: scheme.status === "approved" ? NOW : null,
      content_hash: scheme.status === "approved" ? "c".repeat(64) : null,
      created_at: NOW,
      editable: scheme.status === "draft",
      exam_maximum_marks: exam.maximum,
      questions: exam.questions.map((question) => {
        const answer = scheme.answers.find((a) => a.question_id === question.public_id);
        return {
          question,
          answer: answer
            ? {
                semantic_instructions: null,
                incorrect_guidance: null,
                explanation: null,
                tutor_notes: null,
                required_concepts: [],
                criteria: [],
                ai_suggested: false,
                ai_flags: [],
                ...answer,
              }
            : null,
        };
      }),
      issues,
    };
  };

  backend.extensions.push(async ({ backend: b, route, request, path, method }) => {
    const match = path.match(/^\/tenants\/alpha-tuition\/(exams|classes)(?:\/(.*))?$/);
    if (!match) return false;
    const send = async (status: number, body: unknown) => {
      await b.json(route, request, status, body);
      return true;
    };
    const [, resource, rest = ""] = match;
    const segments = rest === "" ? [] : rest.split("/");

    if (resource === "classes") {
      return send(200, {
        ...mockEnvelope([
          {
            ...classSummary,
            description: null,
            active_student_count: 0,
            created_at: NOW,
            updated_at: NOW,
          },
        ]),
        meta: {
          pagination: {
            current_page: 1,
            per_page: 20,
            total: 1,
            last_page: 1,
            from: 1,
            to: 1,
            has_more_pages: false,
          },
        },
      });
    }

    if (segments.length === 0 && method === "GET") {
      const list = Object.values(exams).map((exam) => ({ ...detail(exam) }));
      return send(200, {
        ...mockEnvelope(list),
        meta: {
          pagination: {
            current_page: 1,
            per_page: 20,
            total: list.length,
            last_page: 1,
            from: list.length ? 1 : null,
            to: list.length || null,
            has_more_pages: false,
          },
        },
      });
    }

    if (segments.length === 0 && method === "POST") {
      const body = request.postDataJSON() as { title: string; maximum_marks: string };
      const exam = {
        public_id: id("01KCE2EEXAM"),
        title: body.title,
        status: "draft",
        maximum: body.maximum_marks,
        questions: [],
        files: [],
      };
      exams[exam.public_id] = exam;
      return send(201, mockEnvelope(detail(exam)));
    }

    const exam = exams[segments[0] ?? ""];
    if (!exam) return send(404, mockError("NOT_FOUND", "Resource not found."));
    const tail = segments.slice(1).join("/");

    if (tail === "" && method === "GET") return send(200, mockEnvelope(detail(exam)));
    if (tail === "questions" && method === "PUT") {
      const body = request.postDataJSON() as {
        questions: (Omit<MockQuestion, "public_id" | "display_order"> & { public_id?: string })[];
      };
      exam.questions = body.questions.map((q, index) => ({
        public_id: q.public_id ?? id("01KCE2EQVEST"),
        question_code: q.question_code,
        display_order: index + 1,
        question_text: q.question_text ?? null,
        instructions: null,
        maximum_marks: q.maximum_marks,
      }));
      return send(200, mockEnvelope(detail(exam)));
    }
    if (tail === "files" && method === "POST") {
      const file = {
        public_id: id("01KCE2EF11E"),
        purpose: "model_answer",
        original_name: "model-answer.pdf",
        mime: "application/pdf",
        size_bytes: 1024,
        page_count: 1,
        sha256: "d".repeat(64),
        status: "ready",
        validation_status: "passed",
        scan_status: "clean",
        scanner: "fake",
        rejection_code: null,
        usable: true,
        inspected_at: NOW,
        uploaded_at: NOW,
      };
      exam.files.push(file);
      return send(201, mockEnvelope(file));
    }
    if (tail === "marking-schemes" && method === "GET") {
      return send(
        200,
        mockEnvelope(
          scheme.lock_version > 1 || scheme.answers.length || scheme.status !== "draft"
            ? [schemeDetail(exam)]
            : [],
        ),
      );
    }
    if (tail === "marking-schemes" && method === "POST")
      return send(201, mockEnvelope(schemeDetail(exam)));
    if (tail === "rubric-extractions" && method === "GET") return send(200, mockEnvelope([]));
    if (tail === `marking-schemes/${SCHEME_ID}` && method === "GET")
      return send(200, mockEnvelope(schemeDetail(exam)));
    if (tail === `marking-schemes/${SCHEME_ID}` && method === "PUT") {
      const body = request.postDataJSON() as {
        lock_version: number;
        answers: Record<string, unknown>[];
      };
      if (body.lock_version !== scheme.lock_version)
        return send(409, mockError("STALE_SCHEME", "Stale."));
      scheme.answers = body.answers;
      scheme.lock_version += 1;
      return send(200, mockEnvelope(schemeDetail(exam)));
    }
    if (tail === `marking-schemes/${SCHEME_ID}/approve` && method === "POST") {
      scheme.status = "approved";
      return send(200, mockEnvelope(schemeDetail(exam)));
    }

    return send(404, mockError("NOT_FOUND", "Resource not found."));
  });
}
