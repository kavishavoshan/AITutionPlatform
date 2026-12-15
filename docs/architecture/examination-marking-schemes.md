# AI Tuition Platform
# Examinations, Private File Storage and Marking Schemes

Document ID: AIT-DOC-023
Version: 1.1 (security, AI infrastructure and file-isolation corrections)
Tasks: AIT-023 (examination management), AIT-024 (private file storage and model answer uploads), AIT-025 (marking scheme management and AI-assisted extraction)
Date: 2026-12-15
Status: Implemented and verified locally

Related documents: docs/architecture/student-classroom-management.md (classroom access), docs/architecture/authentication-authorization.md, docs/database/database-architecture.md (sections 6, 7, 9, 10, 11 and 25), docs/ai/ai-research-summary.md, docs/deployment/examination-ai-deployment.md (production requirements), docs/api/openapi.yaml (tags "Examinations and Marking Schemes" and "Tenant AI Settings").

## 1. Scope

| Area | Status |
|---|---|
| Examinations: create, list, search, filter, detail, edit title/description/schedule, class association | Implemented and tested |
| Versions: questions, maximum marks, instructions and files per version; freeze on "ready"; revise to a new version | Implemented and tested |
| Questions: codes 1, 1(a), 2(b)(i); ordering; Sinhala/English text; exact decimal marks; totals check | Implemented and tested |
| Lifecycle: draft, ready, published, closed, archived through explicit transitions with readiness checks | Implemented and tested |
| Private file storage (local private disk; S3-compatible later), request-time checks, isolated background inspection, malware-scanning boundary, authorized streaming, versioned references, cleanup | Implemented and tested (ClamAV client tested against a fake clamd; no real scanner installed here) |
| Manual marking schemes: model answers, Sinhala alternatives, required concepts, allowed marks, partial criteria, guidance, notes | Implemented and tested |
| Deterministic validation, approval with locking, content hash, immutable approved versions, version history | Implemented and tested |
| AI-assisted extraction: provider interface, Gemini provider with tenant-owned keys, restricted test provider, prompt, response validation, queued job with claim/lease, usage logs and budget reservations | Implemented; tested with the test provider and an HTTP-faked Gemini client; **not live-verified** |
| Tenant AI settings: encrypted tenant credentials, approved model catalog, monthly budget (owner only) | Implemented and tested |
| Student-facing examinations and submissions (AIT-026), AI marking, verification, correction, results | Out of scope |
| Production ClamAV service and inspector sandbox, AI marking (AIT-028/029), usage adjustments | Deferred / deployment (section 14) |

## 2. Database changes

Seventeen additive migrations: `2026_12_15_110000` to `110900` (examinations and files) and `111000` to `111600` (AI configuration and accounting). Rollback drops them in reverse order (verified on the test database). Tenant tables use composite `(tenant_id, …)` foreign keys and RESTRICT deletes. Marks are `DECIMAL(9,3)`; budgets and prices `DECIMAL(18,6)` / `DECIMAL(14,6)`.

| Table | Purpose | Key constraints |
|---|---|---|
| stored_files | Private file metadata: disk, generated object key, display name, MIME, size, SHA-256, pages, image size, purpose; lifecycle `status`, `validation_status`, `scan_status`, `scanner`, `rejection_code`; inspection claim `inspection_token`, `inspection_lease_until`, `inspection_attempts`; `inspected_at`, `detached_at` | `UNIQUE(disk, object_key)`; CHECK statuses; **CHECK a ready file passed validation and has a clean scan or the development bypass** |
| exams | Title, description, class, lifecycle status and timestamps, schedule (UTC), current version | `(tenant_id, id, current_version_id)` → exam_versions `(tenant_id, exam_id, id)`; CHECK status and `closes_at > opens_at` |
| exam_versions | version_no, instructions, maximum marks, frozen_at | `UNIQUE(tenant_id, exam_id, version_no)` |
| exam_questions | public_id, code, order, text, instructions, maximum marks | `UNIQUE(tenant_id, exam_version_id, question_code)` and `(…, display_order)` |
| exam_files | Files attached to a version | `UNIQUE(tenant_id, exam_version_id, file_id)` |
| marking_scheme_versions | status draft/approved/retired, source, lock_version, approver, approved_at, content_hash | CHECK approved rows have approver, time and hash |
| model_answers / marking_criteria | Answer content, ai_suggested, ai_flags; partial criteria | Composite FKs: scheme and question belong to the same version |
| exam_rubric_selections | Approved scheme selected for a version | `UNIQUE(tenant_id, exam_version_id)` |
| rubric_extractions | Status, input hash, provider, model, model version, prompt version and **prompt hash**, **credential source**, attempts, tokens, duration, failure code, result, **claim_token, lease_until** | Generated `in_flight_key`, `UNIQUE(tenant_id, in_flight_key)` |
| ai_models (global) | Approved model catalog | `UNIQUE(provider, model_code)`; seeded by `AiCatalogSeeder` |
| ai_price_versions (global) | Price per million input/output/thinking tokens, currency, effective period, source URL | `UNIQUE(model_id, service_tier, currency, effective_from)`; CHECK rates ≥ 0 and period order |
| tenant_ai_credentials | Encrypted key, key version, last-four hint, status active/revoked, creator/revoker | Generated `active_key`: one active credential per tenant and provider |
| tenant_ai_settings | Provider, billing mode `tenant_key`, enabled, primary model, active credential, budget unit and monthly limit, lock_version | `UNIQUE(tenant_id, provider)`; credential FK scoped to the tenant |
| ai_budget_limits | Monthly ledger per tenant and unit: limit, reserved, consumed, uncertain | `UNIQUE(tenant_id, period_start, unit)`; CHECK amounts ≥ 0 |
| ai_budget_reservations | One per provider attempt (`attempt_key`), status reserved/settled/released/uncertain, expiry | `UNIQUE(tenant_id, attempt_key)` |
| ai_usage_logs | Append-only usage per attempt (tokens NULL = unknown, outcome, estimated cost, price version, accounting status) | `UNIQUE(tenant_id, attempt_key)` |

Deviations from the database architecture:

| Design | Implementation | Reason |
|---|---|---|
| exam_classes per version | `exams.class_id` | Phase 1 papers belong to one class |
| Title per exam version | Title on exams | Title is not academic content |
| stored_files quarantined/ready/rejected/deleted | pending/ready/rejected/deleted plus validation and scan statuses | "pending" is the quarantine state; validated and scanned stay distinct |
| ai_jobs / ai_attempts | rubric_extractions with claim/lease; `attempt_key` (`rubric_extraction:<ulid>:<n>`) | Extraction is not tied to a submission; maps onto ai_attempts with AI marking |
| ai_prompt_versions | Prompt versioned in code with a content hash recorded per extraction | One prompt; a table comes when prompts become operator-managed |
| verifier/advanced models in tenant_ai_settings | Primary model only | Added with AIT-028/029 |
| ai_usage_adjustments, FX snapshots | Not created | Manual reconciliation deferred; one unit per tenant budget |

## 3. Authorization

No new permissions. Existing catalog: `examinations.view/manage`, `marking_schemes.view/manage/approve` (owners and tutors), `ai_credentials.manage` (owners only), plus classroom access (AIT-022).

| Capability | Tenant owner | Assigned tutor | Other tutor | Student | Platform admin |
|---|---|---|---|---|---|
| List/view examinations, files, schemes, extractions | All in tenant | Own classes | 404 | 403 | 404 (no membership) |
| Create/edit examinations, questions, files, lifecycle | Yes | Own classes | 404 | 403 | 404 |
| Create/edit/discard draft schemes, request extraction | Yes | Own classes | 404 | 403 | 404 |
| Approve schemes | Yes | Own classes | 404 | 403 | 404 |
| Download model answers | Yes | Own classes | 404 | 403 | 404 |
| AI settings, credentials, budget (`ai_credentials.manage`) | Yes | 403 | 403 | 403 | 404 |

`ExamAccess` scopes examinations to classes visible through `ClassroomAccess`. Every mutation locks the tenant row, re-verifies the actor (active, password current, permissions), locks the examination and re-checks classroom access, so a tutor removed from a class during a request is refused. Out-of-scope identifiers are reported as 404. The password-change route audit covers every new route.

## 4. Examination lifecycle

```
draft --mark-ready--> ready --publish--> published --close--> closed
  |                     |                                       |
  +------archive--------+---------------archive-----------------+
ready --revise--> draft (new version)        draft (locked) --revise--> draft (new version)
```

- **Mark ready** requires: questions present; question marks add up exactly to the maximum; question paper and model answer uploaded; an approved, complete marking scheme selected; an active class with an active tutor (tutor role). It freezes the version.
- **Publish** additionally requires a future schedule and enrolled students. Student access and submissions are delivered by AIT-026; no student endpoint exists yet.
- **Editable version** = examination in draft, version not frozen, and no approved or retired scheme for the version. Approving a scheme therefore locks questions, marks and files.
- **Revise** (from a locked draft or from ready; not once published) creates version n+1 with copies of the questions (new identities), the same immutable stored files and a draft copy of the selected approved scheme; the examination returns to draft. Earlier versions, their files and schemes are never changed.
- Times are entered as tenant-local wall-clock values and stored as UTC; responses include both.

## 5. Questions and marks

- Codes match `^[0-9A-Za-z]{1,10}(\([0-9A-Za-z]{1,10}\)){0,3}$` (1, 12, 1(a), 2(b)(i)), unique per version, case-insensitive.
- The client sends the complete ordered list; questions keep identity through `public_id`, so code changes keep their marking scheme entries. A two-phase update avoids transient unique-key collisions on reordering.
- Marks are canonical decimal strings with at most three decimals, validated by `MarkValue` and handled with bcmath (`App\Support\Decimal`); the frontend uses integer thousandths (`lib/marks.ts`). Nothing is rounded: invalid values are rejected.
- Optional-question scoring is not implemented: every question counts towards the total.

## 6. Private file storage and validation lifecycle

| Aspect | Implementation |
|---|---|
| Disk | `academic` (local `storage/app/private/academic`, `serve` false). `ACADEMIC_FILES_DISK` can point to an S3-compatible private disk |
| Object keys | `tenants/<tenant ulid>/<purpose>/<ulid>`: generated, never from the filename; never returned by the API |
| Display name | `basename` of the client name with control and bidi characters removed; display only |
| Never accepted | SVG, HTML, scripts, executables, archives, anything not PDF/JPEG/PNG/WebP |
| Access | Authorized streaming of **usable** files only (pending, rejected, or bypassed outside development: 409 `FILE_NOT_AVAILABLE`), scoped to the tenant, the examination and classroom access; `Cache-Control: private, no-store`, `nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, ASCII-safe filename. Audited. Students and platform administrators have no route |
| Abuse limits | 20 files per version; ≤ 10 files awaiting inspection per tenant (429 `FILE_INSPECTION_BUSY`); 2 GB stored per tenant (409 `STORAGE_QUOTA_EXCEEDED`); upload throttle 30/min per user, 300/hour per tenant. Counts are taken under the tenant row lock |

**Lifecycle**

```
upload request: size, finfo type, extension, PDF signature, image header dimensions (cheap, bounded)
   -> object written privately -> stored_files(status pending) + exam_files in one transaction
   -> InspectStoredFileJob queued after commit (queue "files", file id + tenant id only)
worker: claim (token + lease) -> private temporary copy (checksum verified)
   -> isolated inspector process (structure, encryption, page count, image decode)
   -> malware scanner (ClamAV) -> ready | rejected (bytes deleted at once, reason kept)
```

| State | Meaning | Usable for readiness, approval, extraction, download |
|---|---|---|
| pending | Awaiting or undergoing inspection and scanning | No |
| ready, scan clean | Passed inspection and malware scanning | Yes |
| ready, `not_scanned` | Development bypass (local/testing only) | Only in local/testing; never in other environments, even if the row is copied |
| rejected | Invalid, infected, or inspection/scanning failed after retries; bytes deleted | No (reason shown; removable; detached after 72 hours) |
| deleted | No longer referenced; object removed | No |

**PDF processing isolation.** Untrusted PDFs (smalot/pdfparser) and images are parsed and decoded only in a separate PHP process started by `InspectorProcess` (`bin/inspect-document.php`), never in a web request or the worker process:

- `memory_limit` (256 MB) and `max_execution_time` (60 CPU seconds) apply to the child only; smalot's decode limit (64 MB) and discarded image content still apply inside it;
- a wall-clock timeout (90 s) kills the child;
- every inherited environment variable is removed except PATH and OS temp/system variables, so `APP_KEY`, database passwords and AI keys are not in the child's environment;
- the child does not boot Laravel or open connections; it reads one private temporary copy and prints one JSON line; errors are not displayed;
- stdout (4 KB) and stderr (64 KB) are bounded; anything other than one valid JSON object is a failure, and the page count is re-checked by the parent;
- **production sandbox (required):** without an OS sandbox the child still runs as the worker's OS user (it could read files that user can read, inherit open descriptors, use the network) and native image-library memory is outside PHP's `memory_limit`. `academic:check-deployment` therefore fails in production unless `ACADEMIC_FILES_INSPECTOR_PREFIX` wraps the child in a sandbox (separate unprivileged user, no network, read access only to the temporary directory, memory/CPU limits); see the deployment document.

A crash, fatal error, memory exhaustion or timeout ends only the child. Timeouts, crashes and scanner errors are retried once (2 attempts, 30 s delay), then the file is rejected (`INSPECTION_TIMEOUT`, `INSPECTION_CRASHED`, `SCAN_FAILED`); invalid output is not retried. A pending file not completed within 30 minutes (lost worker) is rejected by the pruner. One worker holds a file's inspection lease; duplicate deliveries do nothing; results are written only with the claim token. Tenant page limits (clamped to platform maxima) are enforced on the inspector's page count; encrypted (including `#xx`-escaped `/Encrypt`), malformed and unsupported documents are rejected.

**Malware scanning.** `DocumentScanner` boundary with `ClamdScanner` (clamd `INSTREAM` over TCP or a Unix socket) and a test-only `FakeScanner`. Scan statuses: pending, clean, infected, failed, not_scanned. `ScannerResolver` fails closed: production needs `ACADEMIC_FILES_SCANNER=clamav` (otherwise `SCAN_UNAVAILABLE`); the fake is refused outside the testing environment; `none` is an explicit development bypass allowed only with `ACADEMIC_FILES_SCAN_REQUIRED=false` in local/testing, labelled "not malware-scanned", never "clean". Infected files are rejected (`MALWARE_DETECTED`), bytes deleted, only the signature name audited. **No real ClamAV service is installed in this environment**; the client is tested against a fake clamd process. Integration procedure: deployment document.

**Cleanup** (`academic-files:prune-orphans`, hourly): (1) stale pending files are rejected; (2) rejected files older than 72 hours are detached (they cannot be in frozen versions); (3) files referenced by no version for longer than 60 minutes after `detached_at` are marked deleted, each re-checked under a row lock, skipping tenants with an extraction in flight; (4) objects of deleted/rejected rows, and objects without a row older than the grace period, are removed. Objects of pending and ready rows are never touched; files of frozen or approved versions are always referenced. Removing a file from a draft keeps copies referenced by earlier versions. Failed uploads are compensated immediately; storage failures leave rows pending (then rejected) or objects orphaned (then removed), never a ready row without bytes.

New dependency: **smalot/pdfparser ^2.15** (LGPL-3.0; 2.12.x had advisories and is excluded). Pure PHP. Used only inside the isolated inspector.

## 7. Marking schemes

- One draft per examination version; drafts are created empty, from another scheme of the same version, by revision copy, or by AI extraction.
- **Content per question:** canonical answer (Sinhala supported, ZWJ preserved), accepted alternatives, required concepts, semantic marking instructions, allowed marks, partial criteria (code, description, marks, concepts), incorrect-answer guidance, correct-answer explanation, tutor notes. Marking is meaning-based: alternatives are examples, not an exhaustive list (for example "පරිසර හිතකාමී" and "සොබාදහමට හිතකර").
- **Deterministic validation** (`MarkingSchemeValidator`): every question has a model answer; allowed marks are valid decimals, strictly increasing, include 0 and the question maximum and never exceed it; criteria, when present, have descriptions and add up exactly to the question maximum; the questions add up exactly to the examination maximum. Issues are returned with every scheme and must be empty to approve.
- **Optimistic concurrency:** saves send `lock_version`; a stale editor receives 409 `STALE_SCHEME` and nothing is overwritten. Saves replace the whole draft in one transaction.
- **Approval** (`marking_schemes.approve`): tenant → actor → examination → scheme locks; lock_version check; validation; **every file of the version must be usable** (inspected and scanned; 409 `FILES_NOT_VALIDATED`); SHA-256 `content_hash` over a canonical serialization of the version identity, total and instructions, questions (code, text, instructions, order, maximum marks), answers, alternatives, allowed marks, concepts, criteria, guidance and source file hashes; approver and time recorded; the previously approved scheme is retired; the new scheme is selected for the version. Audited.
- **Immutability (actual guarantees):** services refuse changes to approved/retired schemes and frozen versions; Eloquent model guards (`MarkingSchemeVersion`, `DraftSchemeGuard`, `FrozenVersionGuard`, `ExamVersion`) throw on updates and deletes; RESTRICT foreign keys prevent deleting referenced versions, schemes and files; a CHECK requires approver, time and hash on approved rows. These are **application-level** protections: raw query-builder or SQL writes, or a database user with UPDATE/DELETE privileges, can bypass the model guards. No triggers are used. Production needs least-privilege database accounts (deployment document); the content hash makes later changes detectable.
- Future marking jobs must reference the `exam_rubric_selections` scheme of the submission's examination version and store its `content_hash`.

## 8. AI-assisted extraction

```
POST /exams/{id}/rubric-extractions
  -> AiProviderResolver (tenant provider, model, credential, budget; fail closed)
  -> ExtractionService (locks, permission + class access, usable model answer files, none pending, size/page limits, request limits, duplicate check)
  -> rubric_extractions row (pending) -> ExtractMarkingSchemeJob dispatched after commit (extraction id + tenant id only)
Job: claim (running, claim_token, lease) -> JobTenantContext (requester membership)
  -> re-check requester, classroom access, AI configuration, input hash
  -> read usable model answer files (checksum verified)
  -> per attempt: extend lease -> (retries) resolve configuration again -> reserve budget -> provider call -> settle + usage log
  -> ExtractionResponseValidator -> guarded completion -> draft scheme (ai_suggested) or result only
```

| Control | Implementation |
|---|---|
| Provider interface | `AiProvider` (`name`, `paid`, `generateJson`); `GeminiProvider` (adapted from the AIT-005 research client) and `FakeAiProvider` |
| Provider selection | `AiProviderResolver`, when the request is accepted and again in the job before the first and every retried call. `AI_PROVIDER=gemini` (default) or `fake` |
| Test provider restrictions | `fake` only in local/testing **and** with `AI_FAKE_PROVIDER_ALLOWED=true`; otherwise 503 `AI_PROVIDER_NOT_PERMITTED`. It never invents suggestions (empty extraction unless a test queues output). Recorded as provider `fake`, model `fake-model`, credential source `none`; the API returns `is_test_provider`, schemes carry `ai_provider`, and the interface labels the output "Test provider (not real AI)". `academic:check-deployment` fails if production uses it |
| Tenant credentials | Phase 1: the tuition client's own Gemini key, managed by the owner (`ai_credentials.manage`). Encrypted at rest with Laravel's encrypter (AES-256 with MAC, `APP_KEY`; rotation through `APP_PREVIOUS_KEYS`); hidden from serialization; never returned (only `configured` and the last four characters), logged, audited (credential public id only) or queued. Replacing revokes the previous key; removing it stops queued and retrying jobs because the configuration is resolved again before each call. Undecryptable credentials fail closed (`AI_CREDENTIAL_INVALID`). The key travels in a `SecretValue` (redacted in dumps, JSON and strings; refuses serialization) and is placed only in the `x-goog-api-key` header |
| No fallback | Missing credential: 409 `AI_CREDENTIAL_MISSING`. The platform `GEMINI_API_KEY` is used only with `AI_ALLOW_PLATFORM_KEY=true` outside production (explicitly authorized local research; credential source `platform_research`). Never another tenant's key |
| Models | Only enabled `ai_models` rows also on `AI_GEMINI_ALLOWED_MODELS`; no free-form identifiers. A model, provider or credential change during a job fails it (`AI_CONFIGURATION_CHANGED`); no fallback to other models |
| Prompt and request | Prompt `rubric-extraction-v1` (content hash stored per extraction); temperature 0; JSON response with schema; max output tokens 8192; connect 15 s, timeout 120 s; documents inline |
| Prompt injection | Instructions only in the system instruction; documents and the question list are declared data. Not relied on as a security boundary: authorization, approval, the question list and maximum marks are decided by the server and output is validated |
| Output validation | JSON and structure required; response body ≤ 1 MB, text ≤ 512 KB; unknown question codes discarded and flagged; **a code appearing more than once is ambiguous: all its entries are discarded and flagged**; maximum marks always from the database; invalid allowed marks replaced by 0 and full marks and flagged; missing answers and questions flagged (nothing invented); low confidence, ambiguity and unmatched content flagged; text bounded and control/bidi characters removed. Output can only create a new draft for the current editable version |
| Retries | At most 3 attempts (capped), only for retryable failures, exponential backoff; each attempt re-checks the configuration (retries) and reserves budget first. Quota exhaustion, authentication and request errors are not retried |
| Request limits | 20 per day and 100 per month per tenant; throttle 5/min per user and 20/hour per tenant; ≤ 14 MB and ≤ 40 pages of input; one in-flight extraction per version |
| Exactly-once | Claim by guarded UPDATE (`pending → running` with token and lease); duplicate deliveries claim nothing. Every write requires the token **and an unexpired lease**; the lease is extended per attempt, so an expired job cannot start another attempt or overwrite a newer outcome. `$tries = 1`; the queue failure handler fails only never-claimed rows |
| Stale recovery | Pending rows not picked up within 15 minutes and running rows past their lease are failed `STALE` when the version is next used. They are **not** re-run automatically (a running one may have been billed; its reservation becomes uncertain) |
| Timeouts | Job timeout 480 s ≥ 3 × (15 + 120) s + backoff; lease per attempt = provider timeouts + 120 s; queue `retry_after` must exceed the job timeout (checked by `academic:check-deployment`; recommended 600 s) |
| Audit | Requested (provider, model, credential source), completed, failed and limit-reached events; never document content, suggestions or keys |

## 9. AI usage and budget protection

- **Usage log** (`ai_usage_logs`, append-only at the model level): one row per provider attempt with tenant, purpose, subject, attempt number, provider, model and returned model version, prompt version, credential source and id, input/output/thinking/total tokens (NULL when not reported, distinct from zero), duration, outcome (succeeded/failed/unknown), error code, estimated cost, cost unit, price version and accounting status (estimated, unpriced, uncertain, not_billable).
- **Budget** (owner setting): a monthly limit in a currency with a configured price (USD, LKR) or in tokens (`TOKENS`, usable without prices). Paid calls are refused without a budget (`AI_BUDGET_NOT_CONFIGURED`), and a monetary budget is refused without a current price version (`AI_PRICING_MISSING`). Prices are entered by the platform operator with `php artisan ai:price-version` from the provider's current price list; nothing is hardcoded; estimates are not invoices.
- **Reservation before each paid attempt:** inside one transaction the tenant's AI settings row and then the month's budget row (tenant timezone) are locked `FOR UPDATE`; the **current** limit and unit are read from the settings (a changed unit fails with `AI_CONFIGURATION_CHANGED`). The reservation is a conservative upper bound: pages × 1600 + 4000 prompt tokens + max output tokens + 8192 thinking tokens (priced at input, output and thinking/output rates for monetary budgets). It is granted only if `limit − reserved − consumed − uncertain` covers it; concurrent workers serialize on the locks. An exhausted budget fails the extraction before any request is sent (`AI_BUDGET_EXCEEDED`).
- **Settlement** (one transaction with the usage log): answered → reported usage consumed (whole reservation if usage was not reported); rejected before processing (4xx, rate limit) → released; unknown (timeout, connection loss, 5xx, oversized response, crash) → moved to `uncertain`. Reservations never settled (worker killed) become uncertain after expiry (`ai:reconcile-reservations`, every 15 minutes). Uncertain amounts are never released automatically. A provider may charge more than reserved; later reservations then fail.
- The same tables and the `AiBudget` service are intended for AI marking (AIT-028/029); attempt keys become ai_attempts ids.

## 10. Frontend

| Route (`/t/[tenantSlug]/[workspace]/…`) | Content |
|---|---|
| `examinations` | List with search and status filter; create dialog (class, title, maximum marks, schedule in tenant time). Students keep the placeholder until AIT-026 |
| `examinations/[examId]` | Status and lifecycle actions with confirmation; readiness checklist; details and schedule; question editor (add, reorder, exact totals, duplicate-code check); files (drag and drop, progress, formats and limits, preview/download through authenticated Blob fetch, removal); marking scheme history, draft creation and AI extraction status with review notes |
| `examinations/[examId]/marking-schemes/[schemeId]` | Question navigation with issue indicators; model answer, alternatives, concepts, allowed marks, partial criteria, guidance and notes; AI-suggested content marked until edited; validation summary; save with lock_version and conflict message; approval confirmation; approved/retired read-only view with content hash |

| Tenant settings → AI assistance (owners only) | Availability status, test-provider notice, write-only key field (password input; cleared from component state on submit and from mutation state when the request ends; never displayed except the last four characters), remove key, enable, approved model, budget unit and monthly limit, current-period limit/used/uncertain/available with an "estimates, not invoices" note |

File rows show **Checking…**, **Checked**, **Not malware-scanned (development)**, **Not scanned: unavailable** (bypassed files outside development) or **Rejected** with the reason; preview and download appear only for usable files. The examination page polls every 3 s while any file is pending and stops when none is or when the page is left; extraction status polls likewise. AI drafts from the test provider show a warning banner in the editor; a stale save shows a "Load the latest version" recovery action. Query keys are scoped by tenant and user (`academicKey`); mutations are bound to the originating tenant and session (`useTenantMutation`). File bytes are in-memory Blobs with revoked object URLs; nothing is stored in browser storage. English and Sinhala strings (203 + 89 keys).

## 11. Future integration

- **Student submissions (AIT-026):** reuse `stored_files` with purpose values for answer pages, the same inspector, store, streaming and cleanup; authorize student access to their own submissions through enrollment (`ClassroomAccess`) and exam status (published, within schedule). Model answers and schemes must never be exposed to students.
- **AI marking:** jobs reference the selected scheme (`exam_rubric_selections`) of the frozen examination version and store its `content_hash`; reuse `AiProvider`, retry policy, prompt versioning and the response-validation approach; add the submission-based job, attempt, usage and budget tables from section 10–11 of the database architecture.

## 12. Tests (2026-12-15, local)

Backend feature tests in `tests/Feature/Examinations`: examinations, files, marking schemes, extraction, schema, review regressions, file inspection pipeline (real isolated inspector plus fixture scripts for hung, crashing, memory-exhausting, misbehaving and stderr-flooding parsers and an environment check), file lifecycle cleanup, ClamAV client (fake clamd process), tenant AI credentials, AI budget and usage, extraction reliability and safety, scheme integrity, review corrections. Frontend unit tests in `tests/unit/exams`. Mocked browser tests `tests/e2e/exams.spec.ts`; real-backend test `tests/e2e/integration/real-exams.spec.ts` (synthetic PDFs, a queue worker for background inspection, the test provider for extraction; **not Gemini**). Results are in the implementation report.

## 13. Independent security review of the corrections

No critical or high-severity defects were found. Confirmed or practical findings and their fixes (regression tests in `ReviewCorrectionsRegressionTest`, each verified to fail without its fix):

| Severity | Finding | Fix |
|---|---|---|
| Medium | A running job could restore an owner's lowered budget limit (it passed the limit it resolved earlier into the ledger) or charge an old unit | Reservations read the current limit and unit from the locked settings row; a unit change fails the attempt |
| Medium | Retries reused a key that the owner had removed (configuration resolved once per job) | Configuration resolved again before every retry; provider, model or credential changes stop the job |
| Medium (plausible) | The inspector child runs as the worker's OS user without an OS sandbox | Production sandbox prefix required and enforced by `academic:check-deployment`; documented |
| Low | Child stderr unbounded | Errors not displayed; stderr capped at 64 KB |
| Low | A `not_scanned` file (development bypass) would be usable if the database reached another environment | Bypassed files are usable only in local/testing (`StoredFile::usable()` everywhere) |
| Low | The submitted key stayed in the mutation's variables while the settings page was open | Mutation state reset as soon as the request ends; errors kept in component state |
| Low | A job could outlive its lease (no pcntl) and start another paid attempt | Writes require an unexpired lease; the lease is extended per attempt |

## 14. Limitations and deferred work

| Item | Notes |
|---|---|
| Live Gemini extraction | Not verified; follow section 15 with authorization |
| Malware scanning service | Integration implemented and tested against a fake clamd; **a real ClamAV service must be installed before production** (production fails closed without it) |
| Inspector sandbox | PHP limits, the wall timeout, bounded output and the stripped environment always apply; the OS sandbox (separate user, no network, memory/CPU limits) must be configured on the Linux VPS and is enforced by the deployment check. On Windows development only the PHP-level controls apply |
| Database-level immutability | Application guards, RESTRICT foreign keys and CHECK constraints; no triggers. Least-privilege database accounts required |
| Budget reconciliation | Uncertain amounts stay counted for the month; manual adjustments (ai_usage_adjustments) are deferred |
| Price data | No prices are seeded; operators enter current prices or tenants use token budgets |
| Verifier/advanced models, AI marking | AIT-028/029 |
| Multi-class examinations, optional questions, revising a published examination | Not supported |
| Production queue workers, scheduler, HTTPS, storage backups | Required at deployment (deployment document) |

## 15. Controlled live Gemini verification (not executed)

Run only with explicit authorization, in a non-production environment with a separate database, using **synthetic** documents (no student data):

1. Configure `AI_PROVIDER=gemini`, `AI_FAKE_PROVIDER_ALLOWED=false`, `AI_ALLOW_PLATFORM_KEY=false`; run a queue worker for `files,ai,default`; use ClamAV or the explicit development bypass; seed `AiCatalogSeeder`.
2. Create one test tenant. As its owner, open Settings → AI assistance, save **one authorized Gemini key** from a Google Cloud project with a billing cap, choose `gemini-3.5-flash-lite`, set the budget unit to `TOKENS` with a small monthly limit (for example 60000, about two requests), and enable AI.
3. Create an examination with 2 to 4 questions, upload a synthetic Sinhala model answer PDF of 1 to 2 pages (typed text such as "පරිසර හිතකාමී") and wait for "Checked".
4. Request **one** extraction. Confirm: succeeded or a clear failure code; one usage log with provider gemini, the returned model version, token counts and credential source `tenant`; budget consumed equals the reported tokens; the draft is AI-suggested and requires tutor review; nothing is approved; audit logs contain no document text or key.
5. Check a failure path without spending: remove the key and request again (409 `AI_CREDENTIAL_MISSING`, no HTTP call). Optionally lower the limit below one reservation and confirm `AI_BUDGET_EXCEEDED` without a request.
6. Compare the provider console charge with the estimate, then remove the key and delete the test tenant data.
