# AI Tuition Platform — System Architecture

**Document:** AIT-DOC-003 | **Task:** AIT-009 | **Version:** 1.0  
**Date:** 2026-12-14 | **Status:** Proposed baseline, pending review

## 1. Introduction and objectives
Build an AI-assisted Sinhala handwritten examination marking platform for Mr. Thilina, with a reusable multi-tenant foundation for a future commercial SaaS. The system must preserve original evidence, apply tutor-approved marking schemes, verify AI marks, and prevent unsafe publication. The initial workload is 170 students, eight papers per student monthly, averaging two pages: 1,360 papers and 2,720 pages monthly.

## 2. Scope and phases
Phase 1 includes manually provisioned tenant and student accounts, classes, examinations, model answers, rubric approval, private submissions, AI evaluation and verification, correction, exception review, student results, Sinhala feedback, PDF/Excel reports and usage monitoring. Phase 2 adds public marketing, tutor registration, onboarding, subscriptions, payments, configurable branding, invitations and platform-managed AI credits. These commercial modules are not Phase 1 deliverables. Obtain written agreement on reusable IP, client data ownership and commercial reuse before commercialization.

## 3. Requirements and quality attributes
Prioritize tenant isolation, accurate marks, recoverability, accessibility, mobile-friendly uploads, Sinhala Unicode support, traceability and predictable cost. Never equate AI agreement with correctness. Provisional pilot targets: 90% readable-answer transcription accuracy under an agreed metric, 95% marking agreement within a tutor-approved tolerance, and zero known cross-tenant access or arithmetic errors. Targets require representative testing and tutor acceptance; they are not demonstrated guarantees.

## 4. Technology stack
| Layer | Proposed technology |
|---|---|
| UI | Next.js App Router, React, TypeScript, Tailwind, shadcn/ui |
| Forms and server state | React Hook Form, Zod, TanStack Query |
| API | Laravel 13, PHP 8.3+ subject to framework requirements |
| Database | MySQL 8, utf8mb4 |
| Authentication | Laravel Sanctum first-party session authentication |
| Jobs | Database queue locally; Redis and Horizon in production |
| AI | Gemini API through a provider interface |
| Files | Private Laravel filesystem; S3-compatible adapter |
| Reports | Chromium HTML-to-PDF with Sinhala fonts; Laravel Excel |
| Testing | PHPUnit/Pest, Playwright |
| Deployment | GitHub Actions, Nginx, PHP-FPM, Node runtime if SSR required |

Pin supported versions and validate package compatibility during initialization. Python/Pillow remains a research utility, not a required production service.

## 5. High-level architecture
```mermaid
flowchart TD
    U[Student / Tutor / Platform administrator] --> F[Next.js frontend]
    F --> A[Laravel API]
    A --> T[Authentication and tenant authorization]
    T --> M[Business modules]
    M --> D[(MySQL)]
    M --> S[Private document storage]
    M --> Q[Queue and transactional outbox]
    Q --> W[AI workers]
    W --> S
    W --> G[Gemini API]
    W --> D
    M --> R[Report workers]
    R --> S
```
The browser never calls Gemini or receives provider secrets. The API owns business decisions and publication. Workers persist stage results before advancing.

## 6. Multi-tenant architecture
Tenant represents a tuition business, not an individual student. Global users may have memberships in multiple tenants. Tenant-owned records carry tenant_id, and public identifiers use UUID/ULID. Resolve tenant from the requested route and authenticated membership; never trust a client-supplied tenant identifier alone. Use scoped repositories, policies, tenant-aware unique constraints and composite foreign keys where appropriate. Apply the same boundaries to exports, queues, cache keys and storage. Platform administration is separately authorized and audited. Provision one production tenant manually; use a synthetic second tenant in automated tests. Phase 1 URL proposal: app.<domain>/t/thilina. Domain is not selected yet.

## 7. Backend modular architecture
| Module | Responsibility |
|---|---|
| Tenant | Memberships, settings, provisioning |
| Auth/User | Sessions, roles, permissions, identity |
| Student/Classroom | Profiles, subjects, classes, enrollments |
| Examination | Exams, questions, files, availability |
| Rubric | Versioned model answers, allowed marks, approval |
| Submission | Upload validation, ownership, attempts, page manifests |
| AI | Provider adapter, prompts, stages, usage, validation |
| Result | Question marks, totals, revisions, review, publication |
| Reporting | Student/class/exam exports |
| Notification | In-app status and result notices |
| Audit/Security | Access events, changes, operational records |
| Billing/Onboarding | Phase 2 extensions only |

Use controllers for transport, request validators, policies for access, application services for orchestration, domain rules for marking and repositories where useful. Avoid circular dependencies. Modules communicate through explicit services/events; transactions protect state changes.

## 8. Frontend architecture
Use shared layouts and feature modules for tutor, student and platform admin. Tutor views include dashboard, students, classes, exams, rubric editor, submissions, review queue, results and reports. Student views include available exams, uploads, processing status, results and history. Provide Sinhala text rendering, keyboard navigation, responsive layouts, accessible status messages and upload progress. Poll status with bounded backoff initially; no WebSocket requirement. Never rely on frontend route guards for authorization.

## 9. Authentication and authorization
Use first-party Sanctum cookie sessions with CSRF protection and secure HttpOnly cookies. Prefer same-origin reverse proxy for API requests; if separate subdomains are used, configure exact trusted origins, stateful domains and credentialed CORS. Roles: platform administrator, tenant owner, tutor and student. Verify active membership, role, record ownership and exam eligibility on every relevant action. Rate-limit login and uploads, rotate sessions on authentication, hash passwords, audit privileged actions and require MFA for privileged accounts before production where feasible. Phase 2 adds delegated staff roles.

## 10. AI engine architecture
Provisional model configuration: primary gemini-3.5-flash-lite, verifier gemini-3.1-flash-lite, advanced gemini-3.5-flash. Keep model IDs configurable and record actual returned model versions. Research demonstrated semantic marking, 68 offline tests, a successful two-model 3/10 evaluation and page-aware extraction of ten entries across two PDF pages. It did not establish production accuracy or successful live advanced correction.

Pipeline: approve rubric version; freeze submission and page manifest; reserve budget; primary evaluation; validate structured output; independent verification using original evidence and rubric, without primary answers; compare marks, classifications and observed text; advanced re-evaluation for disagreements; deterministic totals; tutor review for unresolved cases; publication gate. Preserve raw and normalized evaluations, prompt/model/rubric versions, document hashes, usage and decision reasons. Never substitute expected text for observed handwriting. Treat document content as untrusted instructions. Canonical correct answers come from the rubric, not generated model answers. Validate explanations separately; suppress unsupported feedback. Both models may share errors, so audit a sample even after agreement.

## 11. Document processing
Accept PDF, JPEG, PNG and WebP after server-side MIME/signature, size, page count and decode checks. Set configurable limits; proposed initial limit 10 MB per document and ten pages, subject to pilot. Reject encrypted, malformed or unsupported documents. Scan uploads, isolate PDF rendering with CPU/memory/time limits, preserve original hashes and page ordering. Direct page-aware PDF processing is the primary proposed path; render ordered images if coverage fails. Validate actual page count independently of AI. Preserve repeated question IDs with page references, and resolve duplicate/conflicting answers explicitly rather than silently choosing one. Distinguish blank, missing and unreadable answers. Controlled multi-page marking remains untested.

## 12. Background jobs and recovery
Persist each evaluation stage and attempt in MySQL. Use a transactional outbox or equivalent reliable dispatch after commit, idempotency keys per submission/rubric/stage, atomic claims and bounded retries. Queue payloads contain identifiers, not API keys or document bytes. Restore tenant context on every job. Use separate AI and report queues. Retry transient transport/HTTP errors with exponential backoff and jitter, honoring provider retry hints; do not retry permanent authentication or exhausted quota blindly. Proposed maximum three attempts per stage across worker restarts, not three attempts multiplied by queue retries. Set worker timeout below queue retry_after and configure provider timeouts accordingly. Resume from last persisted successful stage; failed correction must not discard prior evaluations. Track ambiguous external calls and potentially billable failed attempts.

## 13. Submission and result lifecycle
```mermaid
stateDiagram-v2
    [*] --> Uploaded
    Uploaded --> Validating
    Validating --> Rejected
    Validating --> Queued
    Queued --> Evaluating
    Evaluating --> Verifying
    Verifying --> Correcting: disagreement
    Verifying --> Ready: agreement and validation
    Correcting --> Ready: resolved
    Correcting --> Review: unresolved
    Correcting --> AwaitingCorrection: transient failure exhausted
    AwaitingCorrection --> Correcting: authorized resume
    Review --> Ready: tutor decision
    Ready --> Published: publication gate
    Published --> Superseded: approved revision
```
Any processing stage may enter a recoverable or terminal failure state with a recorded reason. Use atomic state transitions and immutable result revisions. Publication requires complete question/page coverage, valid allowed marks, no unresolved disputes, correct totals and approved publication policy. Initially require tutor approval during pilot; enable automatic publication only after acceptance. Student sees only published results. Re-marking creates a new revision rather than overwriting evidence.

## 14. API architecture
Version routes under /api/v1. Use JSON success envelopes with data and optional meta; errors include stable code, message, field errors and request ID. Use 401/403/404/409/422/429 appropriately. Return 202 for accepted asynchronous work and a status resource. Proposed endpoints: /tenants/{tenant}/students, /classes, /exams, /exams/{exam}/rubrics, /submissions, /submissions/{id}/status, /results, /reviews, /reports and /ai-usage under tenant scope. Define pagination, filtering, idempotency, authorization and OpenAPI contracts in AIT-013. Never expose raw provider errors or private storage paths.

## 15. Storage architecture
Store documents outside the public web root, with tenant-scoped opaque keys and metadata in MySQL. Authorize downloads through API or short-lived signed URLs. Separate original submissions, derived pages, rubric files and exports. Encrypt transport and protect storage/backup access. Define retention and deletion with the client; preserve required audit records without retaining unnecessary student content. Use storage abstraction to migrate to object storage later. No private samples or secrets in Git.

## 16. Security and privacy
Apply least privilege, parameterized queries, output escaping, CSRF, rate limiting, secure headers, secret rotation and dependency scanning. Test IDOR and cross-tenant access across all resources. Encrypt tenant AI credentials with managed application keys; plan rotation and backup recovery. Redact student data and secrets from logs. Obtain appropriate consent and lawful basis for student data, especially minors; review applicable Sri Lankan privacy requirements and Gemini paid-service data terms before sending real papers. Minimize identifiers sent to AI. Restrict support access and audit all privileged operations. Define incident response and deletion procedures.

## 17. AI usage and cost management
Phase 1 uses client-owned API credentials and actual provider billing. Expected monthly requests: 1,360 primary + 1,360 verifier + 136 advanced at an assumed 10% correction rate = 2,856 before retries. Track input, output, thinking tokens, model, attempt, tenant, submission, estimated cost and currency/rate version. Reserve estimated spend atomically before dispatch, reconcile actual usage, cap concurrency and pause new calls when limits are reached. Preserve pending work rather than silently failing. Rs. 5,000/month is an indicative quotation estimate, not a validated ceiling. Actual two-page marking costs and current pricing require verification. Phase 2 may add tenant-owned keys or platform credits and a billing ledger.

## 18. Error handling
Classify validation, authorization, document, transport, provider quota, provider response, budget and internal errors. Record safe diagnostics with correlation IDs. Never publish partial marks as final. Alert operators for exhausted retries, stalled jobs and budget thresholds. Provide authorized retry and review actions with audit records. Preserve original evaluation and canonical rubric when normalizing AI responses.

## 19. Infrastructure and deployment
Initial proposed VPS: 2 vCPU, 8 GB RAM, 100 GB storage; validate capacity with load tests. Nginx terminates TLS and proxies Next.js and PHP-FPM. Run MySQL, Redis, queue workers and scheduler under restricted service accounts. Keep database and Redis private; restrict SSH and use key authentication. Separate development, staging and production configuration and data. GitHub Actions runs lint, tests and builds; deploy approved main releases with migration review, backups, health checks and rollback plan. Use atomic release directories where practical. Never deploy research samples. Commercial hosting should be separately owned unless agreed with the client.

## 20. Testing strategy
Unit tests cover rubric bounds, totals, verification, correction, state transitions and budget arithmetic. Feature tests cover tenant isolation, auth, uploads, API contracts, idempotency, queue recovery and report permissions. Use mocked AI responses in CI; live tests are explicit, budgeted and use anonymized samples. Playwright covers tutor and student journeys. Pilot with 30–50 representative tutor-marked papers; measure transcription errors, question-level marking agreement, false acceptance, review rate, latency and cost. Test controlled multi-page marking and live advanced correction before enabling automatic publication. Include backup restoration and security testing.

## 21. Scalability and performance
Index tenant and common query keys, paginate lists, avoid N+1 queries and stream exports. Limit uploads, concurrent AI jobs and per-tenant queue consumption. Initial target normal processing under 30 seconds and correction under 120 seconds, excluding queue wait and outages; validate rather than guarantee. Monitor queue age and provider limits. Scale workers independently, then storage/database and frontend as demand grows. No microservices or Kubernetes required for MVP.

## 22. Monitoring and backups
Monitor API errors, latency, queue depth/age, job failures, token spend, disk usage, database health and backup completion. Use structured logs and correlation IDs without raw student answers by default. Proposed daily encrypted offsite backups, seven daily and four weekly copies subject to retention agreement; include database, files and necessary key recovery material securely. Proposed RPO 24 hours and RTO 8 hours, subject to testing. Perform restore drills before launch and periodically thereafter.

## 23. Repository structure
```text
AITutionPlatform/
  frontend/              # Next.js app, features, components, tests
  backend/               # Laravel app, Modules, Jobs, routes, database, tests
  marketing/             # Phase 2 public website
  ai-research/           # Standalone prototype and tests
  docs/                  # Requirements, architecture, database, API, AI, security
  infrastructure/        # Deployment configuration
  scripts/               # Operational scripts
  .github/workflows/     # CI/CD
```
Keep main for approved production releases, develop for integration and feature branches for tasks. Require reviewed PRs and CI. Port research logic into tested Laravel services rather than importing hardcoded sample rubrics into production.

## 24. Phase 2 expansion
Add tenant self-registration, verification and provisioning, onboarding wizard, plans, subscriptions, payments with idempotent webhooks, invoices, usage limits, tenant branding, staff invitations and platform administration. Retain tenant-scoped core modules. Add billing and entitlement services without coupling marking rules to payments. Plan data export/deletion, tenant suspension and isolation load tests. Confirm commercial infrastructure, privacy terms and IP rights before launch.

## 25. Decisions, limitations and acceptance gates
| Decision | Rationale / limitation |
|---|---|
| Modular monolith | Lower operational complexity; boundaries permit later extraction |
| Shared tenant-scoped DB | Economical MVP; strict isolation is mandatory |
| Gemini-only provider initially | Research demonstrated feasibility, not production accuracy |
| Two-model verification | Reduces some errors but correlated failures remain possible |
| Direct PDF first | Page-aware extraction demonstrated; full marking pending |
| Private storage | Protect student documents; offsite backups required |
| Queue persistence | Research recovery is in-memory; production persistence not built |
| Automatic publication gated | Requires tutor acceptance and representative validation |

Outstanding: controlled multi-page marking, successful live advanced correction, representative accuracy, actual billing, feedback validation, persistent auditing, budget enforcement and queue resumption. The architecture is a proposed design, not evidence of implemented application features. Review against the committed SRS and client quotation before approval. AIT-010 will specify the ERD, tables, constraints, indexes, migrations and retention rules; AIT-011/012 initialize frameworks; AIT-013/014 define development standards.

## 26. Implementation status (2026-12-16)
Implemented and merged: foundation, authentication, tenants and users (AIT-015 to AIT-020), students and classes (AIT-021/022), examinations, private file storage with isolated inspection and scanning boundary, marking schemes, tenant AI credentials and budgets (AIT-023 to AIT-025). Implemented locally in AIT-026/027: the student examination portal and answer submissions (Submission module: drafts, ordered answer files through the shared inspection pipeline, deadline and grace policy, immutable revisions with a frozen manifest, staff monitoring, AI marking handoff event and manifest contract). Not yet built: AI marking, verification and correction, results and publication, reports. See docs/architecture/student-examination-submissions.md.
