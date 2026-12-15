# AI Tuition Platform
# Student Examination Portal and Answer Submissions

Document ID: AIT-DOC-026
Version: 1.1 (final verification corrections)
Tasks: AIT-026 (student examination portal), AIT-027 (student answer submission management)
Date: 2026-12-16
Status: Implemented and verified locally

Related documents: docs/architecture/examination-marking-schemes.md (examinations, files, inspection and scanning), docs/architecture/student-classroom-management.md (classroom access), docs/database/database-architecture.md (sections 8, 14 and 26), docs/deployment/examination-ai-deployment.md, docs/api/openapi.yaml (tags "Student Portal and Submissions" and "Submission Monitoring"), docs/requirements/phase-1-srs.md (STU-002, SUB-001 to SUB-004, BR-007).

## 1. Scope

| Area | Status |
|---|---|
| Student examination list (search, availability filter, pagination) with subject, class, tutor, marks, schedule and submission state | Implemented and tested |
| Student examination detail: instructions, questions and marks, question paper (after opening), requirements, attempts, submission action | Implemented and tested |
| Answer submissions: drafts, multiple ordered files (PDF, JPEG, PNG, WebP), camera capture, progress, removal, reordering, confirmation, finalization, history, status | Implemented and tested |
| Reuse of private storage, isolated inspection and malware-scanning pipeline (AIT-024) | Implemented and tested |
| Versioning: one slot per student and examination, immutable revisions, tutor-authorized resubmission | Implemented and tested |
| Staff monitoring: roster with counts, filters and search; finalized submission view and file download; resubmission authorization | Implemented and tested |
| AI marking handoff contract (manifest, event) | Implemented (no listener; nothing is marked) |
| AI marking, handwriting recognition, verification, correction, results, reports | Out of scope (AIT-028 onwards) |

## 2. Submission lifecycle

```
                start (open, enrolled, attempt available)
not started ───────────────────────────────────────────► draft
draft ── upload / remove / reorder (open only) ──► draft   (files: pending → ready | rejected)
draft ── discard (any time) ──► (deleted, files deleted)
draft ── finalize (all files usable, window or grace) ──► submitted   [immutable]
submitted ──► queued ──► processing ──► needs_review | completed | failed     (AIT-028/029, reserved)
```

| State | Stored as | Meaning |
|---|---|---|
| Draft, empty | `draft`, phase `empty` | No files yet |
| Pending file inspection | `draft`, phase `inspecting` | At least one file is still being inspected and scanned |
| Ready for submission | `draft`, phase `ready` | Every file is usable (inspected and scanned) |
| Draft with rejected files | `draft`, phase `has_rejected` | A file was rejected; remove it and upload again |
| Submitted | `submitted` | Finalized revision; immutable |
| Queued / marking / tutor review / completed / failed | `queued`, `processing`, `needs_review`, `completed`, `failed` | Reserved for the AI marking pipeline; not set by AIT-027. No marking is simulated |

Only the transitions draft → submitted and draft → discarded are implemented. Draft phases are derived from the file states, not stored.

## 3. Versioning and integrity

- **Slot:** one `submission_slots` row per student and examination (`UNIQUE(tenant_id, exam_id, student_id)`), locked `FOR UPDATE` to serialize draft creation, attempt numbering and finalization. `attempts_allowed` is 1 (BR-007, one submission); a tutor-authorized resubmission raises it (maximum 10).
- **Revisions:** each attempt is a `submissions` row with `attempt_no`. At most one draft per slot (generated `draft_key`, unique). Earlier finalized revisions are never changed; `submission_slots.current_submission_id` points to the latest finalized revision (composite FK: must belong to the slot).
- **Bindings:** a draft records the examination's current (frozen, published) version and the selected approved marking scheme when it is created; composite foreign keys force the version to belong to the examination and the scheme to belong to the version. Finalization re-checks both (`EXAM_CHANGED` otherwise; published examinations cannot be revised, so this is defensive) and copies the scheme's `content_hash` to `rubric_hash`. A later scheme or examination change can therefore never silently change the rubric of an existing submission.
- **Frozen manifest:** finalization normalizes the file order to 1..n, writes `submission_pages` (page number across files, source page within each file, page counts from the isolated inspector), and stores `manifest_hash` = SHA-256 over the tenant, submission, attempt, student, examination version, scheme and rubric hash, and the ordered files (SHA-256, MIME, size, pages) and pages.
- **Immutability (actual guarantees):** services refuse changes to finalized revisions (`SUBMISSION_FINALIZED`); Eloquent guards on `Submission` (only workflow status and failure code may change after finalization; only drafts may be deleted), `SubmissionFile` (only while the submission is a draft) and `SubmissionPage` (never) throw; a CHECK requires time, manifest, rubric hash, pages and files on every finalized row; RESTRICT foreign keys protect referenced rows. These are application-level protections: raw SQL by a privileged database user can bypass the model guards. No triggers are used (deployment document, section 7).
- **Idempotency and concurrency:** finalization runs under tenant (shared) → examination (shared) → enrollment (shared) → slot (exclusive) → submission (exclusive) locks with deadlock retries. A repeated or concurrent finalize request for an already finalized submission returns it with `already_submitted: true` and creates nothing (no second revision, event or page set). The request carries the reviewed `lock_version`; a draft changed in another window is refused (`STALE_SUBMISSION`) rather than submitted unseen. Starting a draft is idempotent (returns the existing draft).

## 4. Deadline policy

All checks use server time (UTC); browser timestamps are never used.

| Situation | Behaviour |
|---|---|
| Before `opens_at` | Examination listed as "Not open yet"; no question text, no question paper (404), no drafts (`EXAM_NOT_OPEN`) |
| Open (`opens_at` ≤ now < effective close) | Drafts, uploads, removal, reordering and finalization accepted |
| Effective close | `closes_at`, or the moment a tutor closes the examination early, whichever is earlier. Closing takes the examination row exclusively, so it is serialized with finalization (shared lock) |
| After the effective close | No new drafts, uploads, removals or reordering (`DEADLINE_PASSED`) |
| Inspection grace (default 30 minutes, bounded 0–120) | A draft can still be **finalized** if every one of its files was stored **and attached** before the effective close (server `created_at` of the stored file and of its `submission_files` link). The upload request takes one server clock reading inside its transaction: the same instant decides acceptance and stamps both rows, so an accepted file is always recorded before the deadline and a request still running at the deadline is refused as a whole. Files still being inspected at the deadline can finish; inspection only records page counts and status, never new content (the SHA-256 is fixed at upload and part of the manifest). Nothing can be added, replaced or reordered after the close; the only change allowed in the grace period is removing a file that was **rejected** (so the remaining valid pre-deadline pages can still be submitted), which cannot improve the answer paper. Submissions made in the grace period are flagged `submitted_in_grace` for tutors |
| After the grace period | Finalization refused; the abandoned draft and its files are purged by the scheduled cleanup |
| Archiving | While students still have drafts, a closed examination cannot be archived until its grace period has ended (`SUBMISSION_GRACE_ACTIVE`) |
| Clocks | All decisions use the application server's clock (UTC). With several application servers, clocks must be NTP-synchronized; a single database clock reading is a possible future hardening |
| Interrupted upload | Nothing is committed; the stored object is removed (compensation) or pruned as an orphan |
| Upload racing the closure | Closing an examination takes its row exclusively while uploads and finalization hold it shared, so they are serialized. A natural deadline is time-based: an upload accepted before it is stamped before it; anything stored or attached after it is excluded by the grace rule (`DEADLINE_PASSED`) |
| Cleanup during finalization | The pruner purges a draft only after locking tenant → examination → submission (the finalization order) and re-checking, under those locks, that it is still a draft and that the grace period has passed |
| Enrollment or account changes | Enrollment rows and the student record are read with shared locks inside the upload/finalize transactions; a concurrent unenrollment or deactivation is serialized and refuses the action (`NOT_ENROLLED`, `STUDENT_INACTIVE`) |
| Closure before opening (cancellation) | The question paper and questions are never released (`paperReleased` requires `closed_at` ≥ `opens_at`) |
| Resubmission | Only when a tutor allowed it and while the examination is open |

## 5. Authorization

| Capability | Student (own) | Assigned tutor | Owner | Other tutor | Other student | Other tenant | Platform admin |
|---|---|---|---|---|---|---|---|
| List/view examinations | Published/closed of classes with an active enrollment; plus history | Staff views (AIT-023) | All | 404 | 404 | 404 | 404 |
| Question paper, questions and version instructions | After opening (not if cancelled before opening) | Yes | Yes | 404 | 404 | 404 | 404 |
| Model answers, marking schemes, extraction data, tutor description, question marking notes | Never returned | Staff only | Staff only | — | — | — | — |
| Start/upload/reorder/remove/finalize | Own draft, active student, active enrollment, open window | No route (`student.*` permissions) | No route | — | 404 | 404 | 404 |
| View own submissions and files | Yes (also after leaving the class) | — | — | — | 404 | 404 | 404 |
| Roster, finalized submissions, files | — | Own classes | All | 404 | 403 | 404 | 404 |
| Allow resubmission | — | Own classes (`examinations.manage`) | Yes | 404 | 403 | 404 | 404 |

Permissions used (no new permissions): `student.examinations.view`, `student.submissions.create`, `student.submissions.view`, `submissions.view`, `examinations.manage`. Every rule is enforced in services (`StudentExamAccess`, `ExamAccess`), not by navigation. Out-of-scope identifiers return 404. Inactive students are refused (`STUDENT_INACTIVE`); students with a pending password change are blocked by the existing middleware. Staff see finalized submissions only; drafts are the student's private work area and appear as "in progress".

**Historical access:** a student who leaves a class keeps read access to examinations they submitted and to their own submissions and files, but cannot start, upload or finalize (`NOT_ENROLLED`). Closed examinations remain visible to enrolled students; archived examinations only through their own submissions.

## 6. File lifecycle

Answer papers reuse the AIT-024 pipeline end to end: request-time checks (size, content type, extension, PDF signature, image header) → private object under `tenants/<tenant>/answer_paper/<ulid>` → `stored_files` (purpose `answer_paper`, status pending) linked through `submission_files` → `InspectStoredFileJob` (isolated inspector process, malware scanner) → ready or rejected (bytes deleted). Files are always uploaded into a submission; there is no endpoint that attaches an existing file identifier, so another student's or tenant's file can never be referenced (`UNIQUE(tenant_id, file_id)` and composite tenant FKs).

| Control | Value |
|---|---|
| Per file | Tenant upload limits (platform maximum 10 MB; types PDF/JPEG/PNG/WebP) |
| Per submission | 20 files, 20 MB, 10 pages (`config/submissions.php`) |
| Awaiting inspection | 10 per student, 300 per tenant for answer papers (separate from the staff limit). Bounds the tenant's inspection backlog |
| Aggregate uploads | 3000 answer files per tenant per hour across all students (bounded 1000–20000), counting files removed again |
| Fair share | 60 uploads per student per hour (bounded 10–200), counting files removed again: upload/remove churn exhausts only the student's own share; at least 50 accounts would be needed to exhaust the tenant allowance |
| Answer-paper storage | Separate per-tenant quota, 10 GB default (`SUBMISSIONS_MAX_TENANT_STORAGE_MB`), checked under the tenant row lock. Staff examination files keep their own 2 GB quota, so neither side can block the other. 170 students × 20 MB maximum is 3.4 GB per examination (typically far less): size disks, backups and retention accordingly |
| Lost inspection jobs | If queuing the inspection job fails after the upload committed, the file keeps its bytes and the scheduled pruner re-queues pending files without a worker (older than 5 minutes, within the attempt limit); claiming is atomic, so duplicates are harmless |
| Rate limits (per user) | Uploads 30/min and 300/hour; submission actions 30/min and 600/hour; downloads 60/min. Per user so one student cannot exhaust a class-wide allowance; the tenant caps above bound all students together |
| Downloads | Usable files only (409 `FILE_NOT_AVAILABLE` otherwise), private no-store headers, audited |
| Cleanup | The pruner never removes files referenced by a submission; rejected files in drafts are detached after 72 hours (draft `lock_version` bumped); drafts that can no longer be finalized are purged with their files; pending answer papers get the stale period plus the grace before stale rejection |

**Capacity for the expected workload.** 170 students × about 2 pages (often 2–4 photos) near a deadline is roughly 340–700 files, within the hourly cap and the 2 GB quota (about 3 MB each ≈ 2 GB per 700 files, so tenants with many examinations need a larger quota or retention cleanup). Inspection runs at about 1–2 s per file per `files` worker (isolated process start plus parsing and scanning); with 4 workers about 300 files are processed in roughly 2–3 minutes. While the tenant has 300 files waiting, further uploads get a short "files are still being checked" response (429) and the client retries; the 30-minute grace absorbs this backlog. Size the worker pool so the backlog clears well within the grace period.

Logs and audit records contain identifiers, MIME types, sizes and hashes only, never file names or document contents.

## 7. Database

Five additive migrations (`2026_12_16_090000` … `090400`): `stored_files` purpose `answer_paper`; `submission_slots`; `submissions`; `submission_files`; `submission_pages` (columns and constraints in the database architecture, section 26). Rollback order verified on the test database; rolling back the purpose change refuses while answer papers exist.

## 8. API

| Method and path (`/api/v1/tenants/{tenantSlug}`) | Permission | Purpose |
|---|---|---|
| GET `/my/exams` | student.examinations.view | Own examinations (search, availability, submission filters) |
| GET `/my/exams/{exam}` | student.examinations.view | Student-safe detail, requirements, attempts |
| GET `/my/exams/{exam}/files/{file}` | student.examinations.view | Question paper stream |
| POST `/my/exams/{exam}/submissions` | student.submissions.create | Create or return the draft (201/200) |
| GET `/my/submissions` | student.submissions.view | History |
| GET, DELETE `/my/submissions/{submission}` | view / create | Detail with files and window; discard draft |
| POST `/my/submissions/{submission}/files` | student.submissions.create | Upload one answer file (multipart) |
| PUT `/my/submissions/{submission}/files/order` | student.submissions.create | `{files: [ids], lock_version}` |
| GET, DELETE `/my/submissions/{submission}/files/{file}` | view / create | Own file stream; remove from draft |
| POST `/my/submissions/{submission}/finalize` | student.submissions.create | `{lock_version, confirm: true}`; idempotent |
| GET `/exams/{exam}/submissions` | submissions.view | Roster with counts (`meta.counts`, `meta.exam`) |
| GET `/exams/{exam}/submissions/{submission}` | submissions.view | Finalized submission with pages, manifest and rubric hashes |
| GET `/exams/{exam}/submissions/{submission}/files/{file}` | submissions.view | File stream |
| POST `/exams/{exam}/students/{student}/resubmission` | examinations.manage | Allow one more attempt (open examinations only) |

Error codes: `EXAM_NOT_OPEN`, `DEADLINE_PASSED`, `NOT_ENROLLED`, `STUDENT_INACTIVE`, `ALREADY_SUBMITTED`, `SUBMISSION_FINALIZED`, `STALE_SUBMISSION`, `NO_FILES`, `FILES_PENDING`, `FILES_REJECTED`, `TOO_MANY_FILES`, `TOO_MANY_PAGES`, `SUBMISSION_TOO_LARGE`, `FILE_INSPECTION_BUSY`, `STORAGE_QUOTA_EXCEEDED`, `FILE_NOT_AVAILABLE`, `EXAM_CHANGED`, `RESUBMISSION_NOT_NEEDED`, `ATTEMPTS_EXHAUSTED`.

## 9. Future AI marking integration (AIT-028/029)

- **Event:** `App\Modules\Submission\Events\SubmissionFinalized` (submission id, tenant id, manifest hash) is dispatched after commit. No listener is registered: nothing is queued, called or charged.
- **Contract:** `SubmissionManifest::forSubmission()` returns the tenant, student, examination version, approved marking scheme and its integrity hash, ordered usable files (stored file ids, SHA-256, MIME, pages), page manifest, attempt, submission time, the stored manifest hash and whether it still verifies.
- **Integrity checks in the contract:** `manifest_valid` (stored hash equals the recomputed manifest) and `rubric_valid` (the stored rubric hash equals the approved scheme's content hash and the scheme still hashes to it); `all_files_usable`.
- **Durable dispatch and recovery (required for AIT-028):** the event is dispatched only after the finalization transaction commits (`ShouldDispatchAfterCommit`); a rolled-back finalization raises nothing. Because an event can still be lost (process crash after commit, queue outage), AIT-028 must not rely on it alone: add a scheduled recovery sweep over `Submission::awaitingMarking()` (finalized revisions still `submitted` that are the slot's current revision; attempts replaced by a resubmission are kept as evidence but not marked) that enqueues marking idempotently, or a transactional outbox row written in the finalization transaction. No outbox exists in the codebase yet. The marking job must claim the submission with a guarded status update (`submitted → queued`, then `queued → processing` with a lease, as the extraction job does) so duplicate events and the sweep cannot start two runs.
- **Rules for the pipeline:** refuse to run unless `manifest_valid` and `rubric_valid` are true; verify each file's bytes against its SHA-256 before sending it; key jobs on (submission public id, manifest hash, stage) so duplicate deliveries are idempotent; process only usable files; move the status through `queued → processing → needs_review/completed/failed` only (the model guard allows nothing else on finalized revisions); reuse `AiProviderResolver`, `AiBudget` and usage logs from AIT-025; never publish results from this table (results are a separate revisioned entity).

## 10. Frontend

| Route (`/t/[tenantSlug]/…`) | Content |
|---|---|
| `student/examinations` | Card list with availability, schedule, marks, tutor and submission state; search, filter, pagination |
| `student/examinations/[examId]` | Schedule, instructions and questions, question paper (Blob preview/download), requirements, attempts, start/continue/view actions |
| `student/submissions` | History |
| `student/submissions/[submissionId]` | Draft editor (multi-file upload with progress, camera capture, ordering with keyboard-accessible buttons, removal, inspection status with polling, confirmation listing the page order, discard) or receipt |
| `[owner\|tutor]/examinations/[examId]/submissions` | Roster with counts, search, filter, pagination, resubmission |
| `[owner\|tutor]/examinations/[examId]/submissions/[submissionId]` | Read-only finalized submission with fingerprints and files |

Query keys are tenant- and user-scoped; mutations are bound to the originating tenant and session (late responses cannot reach another workspace or user); file mutations are not cached (`gcTime: 0`); answer papers are fetched only as in-memory Blobs with revoked object URLs and never written to browser storage. English and Sinhala (137 new keys); existing light/dark themes and mobile-first layouts.

## 11. Local environment

`backend/.env` was extended (appended, existing values unchanged; no duplicate keys; the effective configuration was verified) with development-only settings: `ACADEMIC_FILES_SCANNER=none` and `ACADEMIC_FILES_SCAN_REQUIRED=false` (explicit bypass; files labelled not scanned and usable only in local/testing), `AI_PROVIDER=fake` with `AI_FAKE_PROVIDER_ALLOWED=true`, `AI_ALLOW_PLATFORM_KEY=false`, empty `GEMINI_API_KEY`, inspector limits, extraction limits and `DB_QUEUE_RETRY_AFTER=600`. Run workers for background processing in development (timeouts match the job limits: inspection job 180 s, AI job 480 s; `DB_QUEUE_RETRY_AFTER=600` exceeds both):

```bash
php artisan queue:work database --queue=files --timeout=210 --tries=1
php artisan queue:work database --queue=ai,default --timeout=480 --tries=1
```

A single worker for all queues must use `--timeout=480`. Do not run a worker with the default 60-second timeout: on Linux it would terminate valid inspection and extraction jobs. (On Windows without pcntl, PHP cannot enforce worker timeouts; the job leases and stale sweeps still apply.) `php artisan academic:check-deployment` rejects these settings in production (fake provider, missing scanner, missing sandbox), which existing tests cover.

## 12. Production requirements

Everything in docs/deployment/examination-ai-deployment.md applies (ClamAV, inspector sandbox, separate `files` and `ai` workers, scheduler, `retry_after` 600, HTTPS). In addition: size the `files` worker pool for deadline peaks (section 6); keep the prune schedule running (abandoned drafts, rejected files).

**Scanner outage recovery.** A scanner that is unreachable longer than the inspection retries (2 attempts) rejects files (`SCAN_FAILED`). Before the deadline students simply remove and re-upload. After the deadline they cannot (the page tells them to contact their tutor). Operational requirements: monitor clamd and the `files` queue, alert on `SCAN_FAILED` rejections, and keep clamd highly available near deadlines. If an outage affected students at a deadline, the tutor's options are to keep the examination open longer before the deadline passes, or, after it, to handle the affected students outside the system (a tutor-side late-submission override is not implemented).

## 13. Known limitations

| Item | Notes |
|---|---|
| AI marking | Not implemented; finalized submissions stay `submitted` |
| Scanner outage at a deadline | Files rejected after the close cannot be replaced; no tutor late-submission override yet. Operational mitigation: scanner availability, monitoring and queue capacity (section 12) |
| Production infrastructure | Not verified here: no ClamAV, no inspector sandbox, no production workers; no live AI marking |
| Early closure grace | Files uploaded before a manual closure can still be finalized for 30 minutes |
| Idempotency | State-based (slot lock + status + lock_version) rather than client idempotency keys (`idempotency_keys` table not used) |
| Examination version changes | Published examinations cannot be revised, so a submission's bound version never changes; a draft created before a version change (not possible while published) would be refused at finalization (`EXAM_CHANGED`) |
| Database-level immutability | Application guards, CHECKs and RESTRICT keys; no triggers |
| Page images | `rendered_file_id`/`page_hash` reserved for AIT-028 page rendering |
| History time zone | The student's history list shows times in the device time zone; detail pages use the tenant time zone |
