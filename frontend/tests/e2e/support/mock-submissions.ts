import { mockEnvelope, mockError, type MockBackend } from "./mock-backend";

/*
 * Simulated student portal and submission endpoints (AIT-026/027) for
 * MOCKED browser tests. Uploaded files start "pending" and become "ready"
 * on the next poll, like the background inspection. Rules themselves are
 * proven by backend feature tests and the real-backend integration test.
 */

const EXAM = "01KCE2ESTVDENTEXAM00000001";
const SUBMISSION = "01KCE2ESVBM1SS10N000000001";
const NOW = "2027-01-06T03:00:00+00:00";

const window = {
  timezone: "Asia/Colombo",
  opens_at: "2027-01-05T03:00:00+00:00",
  closes_at: "2099-01-07T03:00:00+00:00",
  effective_close_at: "2099-01-07T03:00:00+00:00",
  finalize_until: "2099-01-07T03:30:00+00:00",
  opens_at_local: "2027-01-05T08:30",
  closes_at_local: "2099-01-07T08:30",
  availability: "open",
  server_time: NOW,
};

const classSummary = {
  public_id: "01KCE2EKA50000000000000098",
  code: "G10",
  name: "Grade 10 Science",
  academic_year: 2027,
  grade_level: null,
  status: "active",
  subject: {
    public_id: "01KCE2ESVB0000000000000098",
    code: "SCI",
    name: "Science",
    status: "active",
  },
  tutor: { membership_public_id: null, name: "Kamala Silva" },
};

const pagination = (total: number) => ({
  pagination: {
    current_page: 1,
    per_page: 20,
    total,
    last_page: 1,
    from: total ? 1 : null,
    to: total || null,
    has_more_pages: false,
  },
});

export function installSubmissionMock(backend: MockBackend) {
  const state = {
    draft: false,
    status: "draft" as "draft" | "submitted",
    lock: 1,
    files: [] as { public_id: string; original_name: string; status: "pending" | "ready" }[],
  };

  const file = (f: (typeof state.files)[number], index: number) => ({
    public_id: f.public_id,
    display_order: index + 1,
    original_name: f.original_name,
    mime: "image/jpeg",
    size_bytes: 2048,
    page_count: f.status === "ready" ? 1 : null,
    status: f.status,
    scan_status: f.status === "ready" ? "clean" : "pending",
    rejection_code: null,
    usable: f.status === "ready",
    uploaded_at: NOW,
  });

  const submission = () => ({
    public_id: SUBMISSION,
    exam: { public_id: EXAM, title: "Science term test", status: "published" },
    attempt_no: 1,
    status: state.status,
    phase:
      state.status === "submitted"
        ? "submitted"
        : state.files.length === 0
          ? "empty"
          : state.files.some((f) => f.status === "pending")
            ? "inspecting"
            : "ready",
    lock_version: state.lock,
    submitted_at: state.status === "submitted" ? NOW : null,
    submitted_in_grace: false,
    file_count: state.files.length,
    page_count: state.files.every((f) => f.status === "ready") ? state.files.length : null,
    total_bytes: state.files.length * 2048,
    manifest_hash: state.status === "submitted" ? "c".repeat(64) : null,
    files: state.files.map(file),
    schedule: window,
    created_at: NOW,
  });

  const mine = () =>
    state.draft || state.status === "submitted"
      ? {
          state: state.status === "submitted" ? "submitted" : "draft",
          draft: state.status === "draft" ? SUBMISSION : null,
          latest:
            state.status === "submitted"
              ? { public_id: SUBMISSION, attempt_no: 1, status: "submitted", submitted_at: NOW }
              : null,
        }
      : null;

  const exam = () => ({
    public_id: EXAM,
    title: "Science term test",
    status: "published",
    class: classSummary,
    maximum_marks: "4",
    ...window,
    my_submission: mine(),
  });

  backend.extensions.push(async ({ backend: b, route, request, path, method }) => {
    const match = path.match(/^\/tenants\/alpha-tuition\/my\/(exams|submissions)(?:\/(.*))?$/);
    if (!match) return false;
    const send = async (status: number, body: unknown) => {
      await b.json(route, request, status, body);
      return true;
    };
    const [, resource, rest = ""] = match;

    if (resource === "exams") {
      if (rest === "" && method === "GET")
        return send(200, { ...mockEnvelope([exam()]), meta: pagination(1) });
      if (rest === EXAM && method === "GET") {
        return send(
          200,
          mockEnvelope({
            ...exam(),
            instructions: "Answer all questions.",
            questions: [
              {
                public_id: "01KCE2EQVEST10N00000000001",
                question_code: "1",
                question_text: "පරිසරය",
                maximum_marks: "4",
              },
            ],
            question_papers: [],
            requirements: {
              allowed_mime_types: ["application/pdf", "image/jpeg", "image/png"],
              max_file_size_mb: 10,
              max_pages_per_file: 10,
              max_files: 20,
              max_total_mb: 20,
              max_pages: 10,
              finalize_grace_minutes: 30,
            },
            attempts: { allowed: 1, used: state.status === "submitted" ? 1 : 0 },
            enrolled: true,
            can_start: state.status !== "submitted",
            submissions: [],
          }),
        );
      }
      if (rest === `${EXAM}/submissions` && method === "POST") {
        const created = !state.draft;
        state.draft = true;
        return send(created ? 201 : 200, mockEnvelope(submission()));
      }
      return send(404, mockError("NOT_FOUND", "Resource not found."));
    }

    if (rest === "" && method === "GET") {
      const items = state.draft
        ? [
            {
              public_id: SUBMISSION,
              exam: { public_id: EXAM, title: "Science term test" },
              attempt_no: 1,
              status: state.status,
              submitted_at: null,
              created_at: NOW,
            },
          ]
        : [];
      return send(200, { ...mockEnvelope(items), meta: pagination(items.length) });
    }
    if (rest === SUBMISSION && method === "GET") {
      const response = submission();
      // Background inspection finishes by the next poll.
      state.files = state.files.map((f) => ({ ...f, status: "ready" }));
      return send(200, mockEnvelope(response));
    }
    if (rest === `${SUBMISSION}/files` && method === "POST") {
      state.files.push({
        public_id: `01KCE2EF11E${String(state.files.length + 1).padStart(15, "0")}`,
        original_name: "page.jpg",
        status: "pending",
      });
      state.lock += 1;
      return send(201, mockEnvelope(submission()));
    }
    if (rest === `${SUBMISSION}/finalize` && method === "POST") {
      const body = request.postDataJSON() as { lock_version: number };
      if (state.status === "submitted")
        return send(200, mockEnvelope({ ...submission(), already_submitted: true }));
      if (body.lock_version !== state.lock)
        return send(409, mockError("STALE_SUBMISSION", "Stale."));
      state.status = "submitted";
      state.lock += 1;
      return send(200, mockEnvelope({ ...submission(), already_submitted: false }));
    }
    return send(404, mockError("NOT_FOUND", "Resource not found."));
  });
}
