# AI Tuition Platform — Phase 1 Software Requirements Specification

| Field | Value |
|---|---|
| Document | AIT-DOC-002 |
| Task | AIT-003 |
| Version | 1.0 draft |
| Date | 2026-12-14 |
| Client | Mr. Thilina |
| Prepared by | Kavisha Voshan Wickramasinghe |
| Status | Proposed baseline — client approval pending |

## 1. Purpose and scope
Deliver a web application for one tuition business to evaluate handwritten Sinhala examination answers using Gemini, independently verify marks, correct answers, and provide student and tutor reports. Build tenant isolation from the outset without implementing commercial SaaS onboarding in Phase 1.

Planning workload: 170 students × 8 papers/month × 2 pages = 1,360 submissions and 2,720 pages/month. These are planning assumptions, not hard quotas. Delivery target: 8–12 weeks. The quotation governs commercial terms; this SRS does not amend them.

## 2. Roles and access
| Capability | Platform administrator | Tutor | Student |
|---|---|---|---|
| Provision initial tenant | Yes | No | No |
| Manage classes, students, exams and rubrics | No by default | Own tenant | No |
| Submit answers | No | No | Own eligible exams |
| Review and revise marks | No by default | Own tenant | No |
| View reports | Operational metadata only | Own tenant | Own published results |
| Configure AI billing | Authorized setup only | Own tenant, authorized owner | No |

Platform administration is operational, not unrestricted access to student content. Support access requires explicit authorization and audit. All permissions are enforced server-side.

## 3. Functional requirements
Priority: M = mandatory for MVP; S = required before Phase 1 delivery unless explicitly deferred by client. Every requirement is subject to acceptance testing.

| ID | Priority | Requirement | Acceptance check |
|---|---|---|---|
| TEN-001 | M | Provision one active tenant manually; associate users through tenant memberships. | Initial tutor can access only assigned tenant. |
| TEN-002 | M | Scope tenant-owned records, files, jobs and reports to authenticated tenant context. | Synthetic second tenant cannot read or modify first tenant data. |
| AUTH-001 | M | Secure login, logout, password reset and session expiry. | Valid login succeeds; invalid credentials and expired sessions fail. |
| AUTH-002 | M | Enforce tutor, student and platform administrator permissions. | Student cannot call tutor endpoints directly. |
| TUT-001 | M | Tutor profile and dashboard with exam and submission counts. | Counts reflect only own tenant. |
| STU-001 | M | Tutor creates, edits, activates and deactivates student accounts. | Inactive student cannot submit or sign in. |
| STU-002 | M | Student views own profile, eligible exams and result history. | Another student's record is inaccessible. |
| CLS-001 | M | Manage subjects, classes and student enrollments. | Only enrolled eligible students see assigned exams. |
| EXM-001 | M | Create draft exam with title, class, instructions, questions, marks and submission window. | Invalid dates and nonpositive maximum marks rejected. |
| EXM-002 | M | Upload question paper and model answer files; edit question mapping. | Tutor can review files and question identifiers. |
| EXM-003 | M | Publish, close and archive exams; preserve historical results. | Draft exams invisible to students; closed exams reject new submissions. |
| RUB-001 | M | Prepare structured marking criteria from model answers with optional AI-assisted extraction. | Tutor can edit and approve criteria before publishing. |
| RUB-002 | M | Support accepted alternatives, required concepts, partial marks and maximum marks. | Equivalent answers can earn marks without exact wording. |
| RUB-003 | M | Version approved rubrics; bind each submission to a specific version. | Later rubric changes do not silently alter existing results. |
| SUB-001 | M | Upload handwritten answer images or PDF; preview and confirm page order. | Valid files accepted; invalid or oversized files rejected. |
| SUB-002 | M | Store files privately; authorize every download. | Unauthenticated and cross-tenant downloads fail. |
| SUB-003 | M | Queue submissions and display processing status. | Student receives submission reference without waiting for AI. |
| SUB-004 | M | Prevent duplicate processing and enforce resubmission policy. | Repeated request does not create duplicate jobs or charges under normal operation. |
| AI-001 | M | Recognize Sinhala handwriting from original pages and map answers to question IDs. | Extracted answers include source page and uncertainty indicators. |
| AI-002 | M | Evaluate semantic meaning against approved rubric, not literal matching alone. | Equivalent Sinhala expressions receive equivalent marks where rubric permits. |
| AI-003 | M | Classify correct, partial, incorrect, unanswered or uncertain; allocate rubric-based marks. | Marks stay within approved bounds; uncertain answers are not treated as wrong automatically. |
| AI-004 | M | Generate correct answer and concise Sinhala explanation grounded in approved rubric. | Feedback does not contradict approved criteria. |
| VER-001 | M | Independently recheck original pages and rubric in a second Gemini call. | Verification stored separately from initial evaluation. |
| VER-002 | M | Validate question IDs, marks, completeness and agreement using backend rules. | Invalid or inconsistent output cannot publish. |
| VER-003 | M | Automatically re-evaluate discrepancies within bounded retry limits. | Resolved cases proceed; unresolved cases enter tutor review. |
| VER-004 | M | Tutor reviews exceptional cases with original pages, AI evidence and editable marks. | Override requires reason and creates audit revision. |
| RES-001 | M | Automatically publish results that pass all verification gates. | Student sees only published result. |
| RES-002 | M | Show total, maximum, percentage, question marks, corrections and feedback. | Totals calculated server-side from validated marks. |
| RES-003 | M | Tutor views student-wise, class-wise and exam-wise results and history. | Filters and totals match underlying records. |
| RES-004 | M | Preserve result revisions and support authorized corrections. | Previous version remains auditable. |
| REP-001 | S | Download individual PDF report with readable Sinhala text. | PDF matches published result and Sinhala renders correctly. |
| REP-002 | S | Export class/exam results to Excel. | Export matches selected filters and permissions. |
| COST-001 | S | Track AI calls, model, token usage, retries and estimated costs per submission and tenant. | Usage totals reconcile with recorded provider responses where available. |
| COST-002 | M | Use client-owned Gemini billing credentials stored securely on backend. | Keys never appear in browser, logs or exports. |
| COST-003 | S | Show usage and budget warnings; enforce configured processing limits. | Budget threshold triggers warning or configured pause. |
| NOT-001 | S | In-app processing and result status notifications. | Published result status visible to student. |
| AUD-001 | M | Audit sensitive actions, rubric approvals, mark overrides and access changes. | Actor, timestamp, action and record reference recorded. |
| ADM-001 | S | Basic operational dashboard for failed jobs, queue health and tenant status. | Authorized administrator can inspect operational failures without unnecessary student data. |

## 4. End-to-end workflow
1. Tutor creates draft exam, uploads question paper and model answers, defines maximum marks and approves a versioned rubric.
2. Tutor assigns exam to classes and publishes it.
3. Student uploads ordered answer pages, confirms submission and receives processing reference.
4. Backend validates files, eligibility, tenant ownership and duplicate requests; queues processing.
5. Gemini extracts handwritten answers and evaluates meaning against rubric.
6. Independent verification call examines original pages and rubric without relying on first-pass conclusions.
7. Backend compares results and validates completeness, mark bounds and totals.
8. Agreement and all gates pass: publish automatically. Disagreement: bounded re-evaluation. Unresolved uncertainty: tutor review.
9. Student receives marks, correct answers and feedback; tutor sees results and exports.

### Submission states
`submitted → queued → processing → verifying → validated → published`

Alternative states: `re_evaluating`, `needs_review`, `failed`. Failed jobs may be retried by authorized action; published revisions must not overwrite historical evidence. State transitions must be atomic and idempotent.

## 5. Business rules and validation
| ID | Rule |
|---|---|
| BR-001 | Tenant context derives from authenticated membership, never an untrusted client identifier alone. |
| BR-002 | Exam cannot publish without approved rubric, valid question IDs and positive total marks. |
| BR-003 | Question IDs are unique within an exam version; question marks cannot exceed maximum or fall below zero. |
| BR-004 | Use fixed precision decimal marks; allowed increments are rubric-defined. Compute totals and percentages in backend. |
| BR-005 | Missing answer and unreadable answer are distinct; unreadable answers require uncertainty handling. |
| BR-006 | Semantic equivalence is accepted only when required concepts and rubric conditions are satisfied. |
| BR-007 | Proposed MVP default: one active submission per student/exam; tutor-authorized resubmission creates a new version. Confirm with client. |
| BR-008 | Published results retain original rubric version, AI evidence and result revision. |
| BR-009 | AI responses are untrusted structured data; invalid schema, unknown questions or nonfinite marks block publication. |
| BR-010 | Uploaded text cannot override AI system instructions or authorize actions. |
| BR-011 | Retry limits, timeouts and cost caps prevent infinite processing; uncertain provider billing outcomes are tracked. |
| BR-012 | Tutor overrides require reason; corrected totals are recalculated and audited. |
| BR-013 | Dates stored consistently (UTC); display in Asia/Colombo by default. |
| BR-014 | Do not silently delete examination history when deactivating users or classes. Retention/deletion follows approved policy. |

### Proposed upload defaults (confirm during feasibility)
JPEG, PNG and PDF; maximum 10 MB per file, 20 MB per submission and 10 pages per submission. Two pages is the expected average, not a hard limit. Validate MIME and actual file content, reject corrupt/password-protected PDFs, restrict dimensions and decompression, and use private randomized storage paths. Scan or safely process untrusted files. No diagram/graph or advanced essay grading in Phase 1 unless separately agreed.

## 6. AI output contract (conceptual)
Each evaluation records submission ID, rubric version, model and prompt version, processing timestamp, question ID, source page, transcription, classification, awarded marks, maximum marks, rubric evidence, uncertainty flags, correct answer, Sinhala feedback and provider usage. Backend validates identifiers against its own records. Confidence scores alone must not determine publication. Verification agreement is not proof of correctness.

Example: model answer `පරිසර හිතකාමී`; student answer `සොබාදහමට හිතකර`. Both may be accepted if the question's rubric treats these concepts as equivalent. A partially correct answer receives only the marks defined by the approved criteria.

## 7. Non-functional requirements
| ID | Requirement / proposed target |
|---|---|
| NFR-001 | Responsive browser UI for desktop and mobile; Sinhala Unicode input and display. |
| NFR-002 | Typical non-AI API requests p95 under 1 second in agreed load test; upload and external processing excluded. |
| NFR-003 | Asynchronous AI processing with visible progress; proposed 95% of ordinary two-page papers within 10 minutes under agreed normal load, subject to provider limits and pilot. |
| NFR-004 | Support 170 students and 1,360 monthly papers; proposed burst test 30 concurrent submissions without data loss. |
| NFR-005 | TLS in production, secure cookies/tokens, rate limiting, validation, least privilege and encrypted AI credentials. |
| NFR-006 | Daily encrypted offsite backups; proposed RPO 24h and RTO 8h, validated by restore exercise. |
| NFR-007 | Structured logs, queue failure alerts and AI usage monitoring; redact credentials and student content. |
| NFR-008 | Maintainable modular monolith, versioned REST API, automated tests and documented deployment. |
| NFR-009 | Accessible forms, keyboard navigation, clear errors and readable contrast. |
| NFR-010 | Separate development/test/production environments; no real student data in Git or ordinary development fixtures. |

## 8. Data privacy and security
Collect only necessary student identity, enrollment, submissions and results. Client must establish appropriate permissions for processing student data, including minors where applicable, and disclosure to the AI provider. Use paid Gemini API with applicable data-processing terms verified before real uploads. Anonymize feasibility samples and remove unnecessary identifiers. Define retention periods, deletion/export process, incident response and authorized access with client before launch. Encrypt transport and secrets; private storage, short-lived authorized downloads, tenant-scoped queries, secure backups and audit logs are mandatory. Do not log raw student answers or credentials by default. Test horizontal privilege escalation, tenant isolation, upload abuse, prompt injection and duplicate job execution.

## 9. Reporting
Student report: student reference, exam, date, total/max, percentage, question-wise marks, classification, correct answer and Sinhala feedback. Tutor dashboard: submission counts by status, class/exam filters, student-wise marks, average and pending review. Excel export contains authorized selected results only; protect against spreadsheet formula injection. PDF must be checked for Sinhala shaping, page breaks and mobile download.

## 10. Acceptance and feasibility gates
Use 30–50 anonymized, tutor-marked representative papers initially, including neat/poor handwriting, equivalent wording, partial answers, blank answers and multi-page answers. Reserve a held-out subset for evaluation; do not tune prompts on it. Tutor resolves ambiguous ground truth. Report sample size and failures, not just average accuracy.

| ID | Proposed acceptance target |
|---|---|
| AC-001 | At least 90% word recognition accuracy on readable handwritten answers, measured against tutor transcription. |
| AC-002 | At least 95% correct question mapping on readable answers. |
| AC-003 | At least 95% agreement with tutor answer classification on held-out readable answers; report uncertain cases separately and overall coverage. |
| AC-004 | At least 95% of evaluated question marks within tutor-agreed tolerance (proposed 0.5 marks); also report exact agreement and total-paper error. |
| AC-005 | 100% of deterministic tests for mark bounds, totals, duplicate handling and invalid schema pass. |
| AC-006 | Zero unauthorized access in defined role and cross-tenant security tests. |
| AC-007 | All unresolved verification discrepancies in test cases withheld from automatic publication. |
| AC-008 | PDF Sinhala rendering and Excel exports pass tutor review. |
| AC-009 | Measured cost per paper and monthly projection recorded, including verification and retries; compare against approximate LKR 5,000/month budget. |
| AC-010 | End-to-end pilot and tutor UAT approved; backup restore and deployment smoke tests pass. |

Accuracy, processing-time and cost targets are proposals, not guarantees. If feasibility fails, adjust supported question types, prompts, model selection or manual review policy with client approval before committing to automatic publication. Report false auto-publication rate and review workload explicitly.

## 11. Phase boundaries
Phase 1: single manually provisioned tutor business, tenant-aware data and access, tutor/student portals, AI marking/verification/correction, reports, basic operational administration and client-owned AI billing.

Phase 2: public business website, self-service tutor registration, automatic tenant provisioning, subscriptions, payment gateway, advanced branding, staff roles, commercial platform administration and optional platform-managed AI credits. These are not Phase 1 deliverables. Separate commercial hosting and reuse/IP rights require agreement.

## 12. Technical direction
Proposed Next.js/TypeScript frontend, Laravel 13 REST API, MySQL 8, Gemini API, database queue locally and Redis in production, private storage, GitHub Actions, Linux VPS. Tenant-aware modular monolith; no separate OCR service or Python runtime required unless feasibility demonstrates a need. Final architecture and database design belong to AIT-009 and AIT-010. Client AI costs are actual provider charges; model IDs and prices must be verified during AIT-004/008.

## 13. Delivery milestones
Weeks 1–2: SRS, AI feasibility, architecture and foundation. Weeks 3–5: authentication, students/classes, exams and submissions. Weeks 6–8: AI evaluation, verification, corrections and result MVP. Week 9: reports and usage. Weeks 10–11: security, performance, pilot and UAT. Week 12: deployment, training and handover. Timeline depends on samples, client decisions and feasibility.

## 14. Open decisions and dependencies
- Client approval of question types, marking increments, resubmission rules, deadlines and report fields.
- Representative anonymized papers and tutor-approved marks; paid Gemini project and budget authorization.
- Student consent/privacy responsibilities, retention and support access policy.
- Written agreement on generic software ownership and future commercial reuse.
- Confirm hosting, backup costs, supported AI model and actual processing cost.
- Confirm post-rotation database connectivity and GitHub branch protection.

## 15. Approval and change control
Draft prepared from the previously discussed quotation scope and project plan; exact quotation PDF has not been re-inspected for this draft. Review against signed quotation before approval. Record client approval, date and document version. Changes affecting scope, cost or delivery require written agreement. Maintain requirement IDs in implementation tasks and acceptance tests.

## 16. Implementation status (2026-12-16)
| Requirement | Status |
|---|---|
| STU-002 (student views eligible exams) | Implemented (AIT-026); results history follows result publication |
| EXM-003 (draft exams invisible to students; closed exams reject new submissions) | Implemented and tested |
| RUB-003 (bind each submission to a rubric version) | Implemented: submissions reference the approved scheme and copy its content hash |
| SUB-001 (upload images/PDF, preview, confirm page order) | Implemented (AIT-027) |
| SUB-002 (private storage, authorized downloads) | Implemented and tested |
| SUB-003 (queue submissions, show status) | Submission reference and status implemented; queuing for AI marking reserved for AIT-028 (handoff event in place) |
| SUB-004 (no duplicate processing, resubmission policy) | Implemented: idempotent finalization, one draft per slot, BR-007 default of one submission with tutor-authorized resubmission |
| BR-007 | Implemented as proposed; confirm with client |
