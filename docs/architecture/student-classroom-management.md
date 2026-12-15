# AI Tuition Platform
# Student, Subject and Classroom Management

Document ID: AIT-DOC-021
Version: 1.0
Tasks: AIT-021 (student management), AIT-022 (subject and classroom management)
Date: 2026-12-15
Status: Implemented and verified locally (uncommitted)

Related documents:

- docs/architecture/tenant-user-management.md (AIT-019/020: account creation, temporary passwords, audit)
- docs/architecture/authentication-authorization.md (permission catalog, password enforcement)
- docs/database/database-architecture.md (section 5 and section 24)
- docs/api/openapi.yaml (tag "Students and Classes": every endpoint below)

## 1. Scope

| Area | Status |
|---|---|
| Students, profiles, single registration with one-time temporary password | Implemented |
| Student search, filters, pagination, detail, profile editing | Implemented |
| Student activation and deactivation (student + membership + exclusive account together) | Implemented |
| Administrator-issued temporary passwords (first credentials and resets) | Implemented |
| Bulk CSV import (template, preview, all-or-nothing execution, idempotency) | Implemented |
| XLSX import | Deferred (no maintained parser in the project; no custom parser written) |
| Subjects: create, list, search, edit, activate, deactivate | Implemented |
| Classes: create, list, filter, edit, activate, deactivate, subject change | Implemented |
| One tutor per class: assign, replace, remove | Implemented |
| Enrollment periods: single and bulk enrollment, end, re-enroll, roster, history | Implemented |
| Reusable classroom authorization (`ClassroomAccess`) | Implemented |
| Student self-service "My classes" | Implemented |
| Attendance, timetables, fees, payments, exams, uploads, marking | Out of scope |
| Existing-account invitations, email/SMS delivery | Out of scope |

## 2. Database changes

All tables are InnoDB/utf8mb4 with BIGINT internal keys, application-generated ULID
`public_id` where the resource is addressed by URL, `UNIQUE(tenant_id, id)`, composite
`(tenant_id, x_id)` foreign keys with RESTRICT, and DATETIME(6) timestamps.

| Table | Purpose | Key constraints |
|---|---|---|
| students | Tenant student identity: code, status, academic level, registration date, credentials issued, deactivated at, `account_disabled_by_tenant` | `UNIQUE(tenant_id, membership_id)`, `UNIQUE(tenant_id, student_code)` (case-insensitive collation), `INDEX(tenant_id, status)`, `CHECK status IN (active, inactive)`, FK membership |
| student_profiles | Display name, optional contact phone and guardian contact | `UNIQUE(tenant_id, student_id)`, `INDEX(tenant_id, display_name)`, FK student |
| student_imports | Completed import record: actor, idempotency key, file SHA-256, counts | `UNIQUE(tenant_id, idempotency_key)`, FK membership; no file contents or personal data |
| tenant_sequences | Per-tenant counters (student codes) | `UNIQUE(tenant_id, sequence)`; rows locked FOR UPDATE |
| subjects | Code, name, description, status | `UNIQUE(tenant_id, code)`, `INDEX(tenant_id, status, name)`, status CHECK |
| classes | Subject, optional tutor membership, code, name, academic year, grade level, description, status | `UNIQUE(tenant_id, code)`, FKs `(tenant_id, subject_id)` and `(tenant_id, tutor_membership_id)`, indexes per section 17, `CHECK academic_year BETWEEN 2000 AND 2100` |
| class_students | Enrollment periods | FKs class and student; generated `active_marker` (1 when active, else NULL) with `UNIQUE(tenant_id, class_id, student_id, active_marker)`; `CHECK (active AND ended_at IS NULL) OR (ended AND ended_at IS NOT NULL)` |

Migrations: `2026_12_15_100000` to `2026_12_15_100600`. Rollback drops tables in reverse
order (children first); verified against the isolated test database.

Same-tenant guarantees at the database level: a class's subject and tutor membership, an
enrollment's class and student, a student's membership and a profile's student must all
share the row's `tenant_id` (composite foreign keys). The tutor *role* cannot be expressed
in SQL and is checked by the service.

### Deviations from the database architecture (section 5)

| Design | Implementation | Reason |
|---|---|---|
| `class_students` UNIQUE(tenant, class, student) | One row per enrollment period; uniqueness of the *active* period via generated column | Ending and re-enrolling must not overwrite history |
| `classes.tutor_membership_id` NOT NULL | Nullable | A class can exist before a tutor is assigned, and a tutor can be removed without deleting the class (one tutor per class is preserved) |
| `students.admitted_at` DATETIME | `admitted_on` DATE | It is a registration date, not an instant |
| — | `students.academic_level`, `credentials_issued_at`, `deactivated_at` | Minimal academic information; credential and lifecycle state |
| — | `subjects.description`, `classes.code`, `classes.grade_level`, `classes.description` | Required by the task's class fields |
| — | `student_imports`, `tenant_sequences` | Idempotent imports; concurrency-safe code generation |

## 3. Backend modules

| Module | Files |
|---|---|
| Student | `StudentService`, `StudentAccountFactory`, `StudentCodeGenerator`, `StudentImportService`, `Support/StudentFields`, `Support/StudentCsv`, `StudentController`, `StudentImportController`, requests |
| Classroom | `ClassroomAccess`, `ClassroomPresenter`, `SubjectService`, `ClassroomService`, `EnrollmentService`, `SubjectController`, `ClassroomController`, requests |
| Shared | `ActorAuthorization::lockTenantAndAssert()` (tenant lock then actor re-check), `AuditLogger`, `TemporaryPassword`, `RoleAssignmentService` |

Every mutating operation runs in one transaction with the locking order
**tenant row → acting membership (re-verified: active, account active, no pending password
change, required permissions) → target rows**, so a concurrent demotion, disablement or
competing change is seen before anything is written.

## 4. Permissions and classroom authorization

New catalog permissions: `academics.administer` (tenant owners) and `student.classes.view`
(students). Existing databases must re-run `AuthorizationSeeder`.

| Capability | Tenant owner | Tutor | Student | Platform admin |
|---|---|---|---|---|
| List/search students | All, full details | Students actively enrolled in their assigned classes; limited fields; no email search | No | No (not a member: 404) |
| Register, edit, activate/deactivate students, issue passwords, import | Yes | No (403) | No | No |
| List subjects | Yes | Yes (read-only catalog; `class_count` counts only their classes) | No | No |
| Create/edit/activate subjects and classes | Yes | No | No | No |
| View classes and rosters | All, including enrollment history | Assigned classes only (others 404); roster shows active enrollments only | No | No |
| Assign tutors, enroll, end enrollments | Yes | No | No | No |
| Own classes (`/my/classes`) | — | — | Own enrollments, tutor name only | No |

Decision recorded for the task's open question: tutors **cannot** create students,
subjects or classes, assign tutors or change enrollments. The catalog gives tutors
`students.manage`/`classes.manage`; these are reserved for class-scoped operations of
future modules (examinations, marking) and are always combined with `ClassroomAccess`.
Tenant-wide administration requires `academics.administer`. This restricts rather than
extends existing grants. An owner who teaches must also hold the tutor role to be assigned
to a class.

`ClassroomAccess` (reusable by examinations, submissions and results):

- `isAdministrator()`, `assertAdministrator()`
- `scopeClasses($query)`: whole tenant for administrators; `tutor_membership_id = actor`
  for tutors; nothing otherwise
- `scopeStudents($query)`: whole tenant for administrators; active enrollment in an
  assigned class for tutors; nothing otherwise
- `findVisibleClass()`, `findVisibleStudent()`: out-of-scope identifiers are 404, so
  public ULIDs cannot be used to probe other records
- `currentStudent()`: the actor's own student record

A disabled tutor membership, a removed tutor role or an ended enrollment removes access on
the next request. Inactive classes stay readable for their tutor and enrolled students.

## 5. Student registration and accounts

Email is required: sign-in is email based (AIT-017) and no alternative identifier exists.
Addresses are never fabricated. Students without an email of their own need a decision by
the business (for example, a guardian-managed address) before onboarding — see section 11.

Single registration (`POST /students`): one address is taken from the account-check budget
(section 6a) before the transaction; then, in one transaction:

1. Tenant lock and actor re-check (`students.manage` + `academics.administer`).
2. Refuse an existing email: 409 `MEMBER_EXISTS` for a member of this tenant, otherwise the
   generic 409 `ACCOUNT_UNAVAILABLE`, which does not say whether the address belongs to another
   tenant, the platform or a disabled account. Existing accounts are never modified or linked
   (the refusal is audited without the email).
3. Use the custom code (upper-cased, must start with a letter or digit) or generate the next
   `STU-000001` under the locked `tenant_sequences` row, skipping numbers taken by custom codes.
4. Create user (bcrypt hash of a `TemporaryPassword`, `must_change_password = true`),
   membership, student role, student and profile; audit `student.registered`.
5. Return the student and the temporary password once with `Cache-Control: no-store`.

Any failure rolls back all records and the sequence increment. A concurrent duplicate email
or code is caught by the unique indexes (409 `REGISTRATION_CONFLICT`).

Status: deactivation sets the student inactive **and** disables the membership; if the
account belongs only to this tenant and holds no platform role it is also disabled
(`account_disabled_by_tenant = true`) and its database sessions are deleted, so the student
cannot sign in (SRS STU-001). Activation restores student and membership, and re-enables the
account only if this tenant disabled it, never an account disabled for another reason.
Whether the account is exclusive is decided from the user's other memberships and platform
role assignments read with `SELECT … FOR UPDATE` inside the transaction (lock order: tenant →
actor → student → membership → user → other memberships and platform roles), so a concurrent
change cannot lead to disabling an account another tenant or the platform relies on.
Disabled students lose access to every tenant endpoint at once (membership check on each
request). Enrollments and history are kept. The users module (AIT-020) now refuses
disable/enable/role changes on student memberships (409 `STUDENT_MEMBERSHIP`), so the two
statuses cannot drift.

Credentials: `POST /students/{id}/temporary-password` issues a new one-time password (first
credentials after an import, or a reset when a student forgets theirs). It is refused for
inactive students and for accounts that also belong to another tenant or the platform
(`ACCOUNT_NOT_EXCLUSIVE`), so one tenant can never reset an account others rely on. The
password comes from `Str::password(20)` validated against the password policy and is stored
only as a bcrypt hash; the response uses `Cache-Control: no-store`; the value is never logged
or audited. Issuing again replaces the previous temporary password, sets
`must_change_password`, clears the remember token and deletes the account's database sessions
(other sessions are also rejected by AuthenticateSession because the password hash changed).
Concurrent issuance is serialized by the row locks; the last committed password is the valid
one. Rate limit: 30 per minute per user, 400 per hour per tenant.

## 6. Bulk import

Format: UTF-8 CSV (BOM optional), comma separated, header row. Columns: `student_code`,
`name`*, `email`*, `contact_phone`, `guardian_contact`, `academic_level`, `admitted_on`
(YYYY-MM-DD). Limits: 512 KB and 500 rows per file (the 170-student initial load fits in
one file; tested). Unknown, duplicate or missing required headers reject the file.

| Step | Behaviour |
|---|---|
| Template | `GET /students/import/template`: header row only, no sample data |
| Preview | `POST /students/import/preview`: validates every row with the single-registration rules, duplicates inside the file (email, code), members of this tenant and existing codes. It never checks accounts outside the tenant and consumes no account-check budget. Writes nothing except an audit record with counts. Row numbers follow the spreadsheet (header = 1). |
| Confirm | Enabled only when every row is valid. The client generates one idempotency key per selected file. |
| Execute | `POST /students/import` with `Idempotency-Key`: takes one account check per distinct address from the budget, then parses and validates again under the tenant lock (preview is never trusted), including global accounts (generic row code `ACCOUNT_UNAVAILABLE`). |

Transaction behaviour:

- **Invalid rows:** nothing is created; 422 `IMPORT_INVALID` with `rows.<row>.<field>` errors.
  No row is silently skipped.
- **Partial failure / interruption:** the whole import is one transaction and rolls back.
- **Repeated submission / lost response:** the same key with the same file (SHA-256) returns
  200 with the original result (`replayed: true`, students looked up live), creates nothing and
  uses no budget; the same key with a different file is refused (409 `IDEMPOTENCY_KEY_REUSED`);
  the same file under a new key fails validation because the emails now exist. `student_imports`
  stores only row numbers and public IDs of created students for this purpose.
- **Concurrent change between validation and insert:** unique indexes stop it (409 `IMPORT_CONFLICT`).

Credentials: imported accounts receive an unusable password (the bcrypt hash of a random
secret that is discarded) and `must_change_password`. No plaintext passwords are generated,
returned, stored or offered for download. When handing over access, the administrator opens
the student and issues a one-time temporary password (rate limited to 30/minute, 400/hour
per tenant). This is the controlled workflow chosen instead of bulk credential delivery.

Spreadsheet formula injection: codes must start with a letter or digit; the browser-generated
check report (`lib/csv.ts`) prefixes cells starting with `= + - @ tab CR` with `'` and
quotes separators.

Audit: `student.import.previewed`, `student.import.executed` (counts and file hash),
`student.import.rejected`, and one `student.registered` per student with `source=import`.

## 6a. Account enumeration controls

Creating an account necessarily tells the creator whether an address is free, so registration
and import are enumeration channels. Mitigations:

| Control | Detail |
|---|---|
| Previews never check global accounts | Repeated previews reveal nothing outside the tenant and cost nothing. Only in-file duplicates, members of this tenant and codes of this tenant are reported. |
| One generic refusal | `ACCOUNT_UNAVAILABLE` for any address used outside the tenant (another tenant, platform administrator, disabled or unaffiliated account). No account details are returned. `MEMBER_EXISTS` is used only for this tenant's members, which the owner can already see. |
| Address-based budget | `EmailCheckBudget`: each address checked against global accounts consumes one unit. 1000 per tenant per day (shared by all owners, so adding owners does not multiply it) and 600 per user per day. Applies to single student registration, CSV import execution and tutor/owner account creation (AIT-020), so no endpoint bypasses it. The initial 170-student import plus retries fits easily. |
| Request limits | Import preview/execute: 10 per minute per user, 30 per hour per tenant. Account creation: 10 per minute per user, 60 per hour per tenant. |
| Audit without addresses | `account.email_check_limit_reached` (operation, requested count) and `student.import.rejected` with an `account_unavailable` count let administrators spot repeated probing; no email lists are recorded. |

Residual risk (accepted for Phase 1, documented): an owner can still learn that up to 1000
addresses per day are unavailable for new accounts — the generic code hides where an account
is used, not that it exists. Email ownership is not verified, so in a multi-tenant deployment
one tenant could also pre-register another business's students' emails ("squatting"). Both
require email verification or an invitation/consent flow before Phase 2.

## 7. Subjects and classes

Subjects have tenant-unique upper-cased codes and are deactivated, never deleted (no delete
endpoint; RESTRICT foreign key from classes). Inactive subjects cannot receive new classes.

Classes have a subject, tenant-unique code, name, academic year (2000–2100), optional grade
level and description, and status. Deactivation blocks new enrollments and keeps history;
activation requires an active subject.

Tutor assignment (`PUT/DELETE /classes/{id}/tutor`, or at creation): the membership must
belong to the tenant, be active with an active account, hold the tutor role and not be a
student membership (422 `TUTOR_NOT_ELIGIBLE`). Re-assigning the same tutor is a no-op;
changes are audited with previous and new membership IDs. Administrators see
`tutor.eligible = false` when an assigned tutor was later disabled or lost the role.

## 8. Enrollment lifecycle

| Action | Rule |
|---|---|
| Enroll (1–500 students) | Class must be active; every student must exist in the tenant and be active, otherwise nothing changes (422 `STUDENTS_NOT_ELIGIBLE`, per-index errors). Already active students are skipped and counted. |
| Duplicate active enrollment | Prevented by the service and by the unique index; concurrent duplicates return 409 `ENROLLMENT_CONFLICT`. |
| End | Active period becomes `ended` with `ended_at`; optional reason in the audit log. |
| Re-enroll | Creates a new active period; earlier periods remain. |
| Student deactivated | Enrollments are kept; access is blocked by the membership. |

Audit: `class.students.enrolled` (list of student public IDs and count),
`class.student.unenrolled`, `class.created/updated/activated/deactivated`,
`class.tutor.assigned/removed`, `subject.*`, `student.*`. Audit payloads never contain
passwords, emails, phone numbers or guardian details; personal fields are recorded by name.

## 9. API contracts

All endpoints are under `/api/v1/tenants/{tenantSlug}` with the standard middleware
(session, active account, password current, tenant membership, permission) and documented
in OpenAPI. Responses use the `ApiResponse` envelope and `Cache-Control: no-store`.

| Method and path | Permission (+ service check) |
|---|---|
| GET /students | students.view (+ scope) |
| POST /students | students.manage + academics.administer |
| GET /students/import/template, POST /students/import/preview, POST /students/import | students.manage + academics.administer |
| GET/PATCH /students/{id} | view: students.view (+ scope); edit: students.manage + academics.administer |
| POST /students/{id}/deactivate, /activate, /temporary-password | students.manage + academics.administer |
| GET /students/{id}/classes | students.view (+ scope) |
| GET/POST /subjects, GET/PATCH /subjects/{id}, POST …/activate, …/deactivate | classes.view; changes classes.manage + academics.administer |
| GET/POST /classes, GET/PATCH /classes/{id}, POST …/activate, …/deactivate | classes.view (+ scope); changes classes.manage + academics.administer |
| PUT/DELETE /classes/{id}/tutor | classes.manage + academics.administer |
| GET /classes/{id}/students | classes.view (+ scope) |
| POST /classes/{id}/students, POST /classes/{id}/students/{studentId}/end | classes.manage + academics.administer |
| GET /my/classes | student.classes.view |

## 10. Frontend

| Route (`/t/[tenantSlug]/[workspace]/…`) | Owner | Tutor | Student |
|---|---|---|---|
| `students` | List, search, status filter, register dialog, import link | Read-only list of their students | — |
| `students/[studentId]` | Overview, profile form, access (credentials, activate/deactivate), classes | Read-only limited view | — |
| `students/import` | Import wizard | Access denied | — |
| `subjects` | List, create/edit dialog, activate/deactivate | Not in navigation | — |
| `classes` | List, filters, create dialog | Assigned classes | "My classes" |
| `classes/[classId]` | Details, edit, activate/deactivate, tutor assignment, roster, bulk enrollment, end enrollment | Read-only details and roster | — |

Implementation notes:

- Data: `services/tenant/{students,classes}-service.ts` (Zod-validated), hooks in
  `hooks/academics/use-academics.ts`; tenant-scoped query keys; the cache of other tenants
  and previous users is cleared by the existing session cache logic.
- Mutations use `useTenantMutation`: requests and cache writes go to the tenant active when
  the mutation started; callbacks run only while mounted and in the same session.
- Temporary passwords live only in dialog component state (`TemporaryPasswordPanel`, shared
  with AIT-020), mutations holding them use `gcTime: 0`, and closing or unmounting discards
  them. Nothing is written to browser storage.
- Confirmation dialogs capture their action when opened so wording cannot flip while closing.
- English and Sinhala strings (239 keys), responsive card/table layouts, existing theme tokens.

## 11. Known limitations and deferred work

| Item | Notes |
|---|---|
| Email required for every student | Sign-in is email based. Minors without an address need a business decision; no fake addresses are created. |
| Credentials after import are issued one student at a time | Deliberate: no bulk plaintext credential output. Up to 400 per hour per tenant. |
| No email/SMS delivery of credentials or password reset links | Temporary passwords are handed over manually; self-service password recovery is still required before production onboarding (AIT-020 limitation). |
| XLSX import | Not implemented; save spreadsheets as "CSV UTF-8". Only comma-separated files are accepted. |
| Account-existence disclosure | Reduced, not eliminated (section 6a): previews check nothing global; registration and import execution report a generic `ACCOUNT_UNAVAILABLE` and are limited to 1000 addresses per tenant per day. |
| Email squatting (Phase 2 risk) | Email ownership is not verified. In a multi-tenant deployment one tenant could register another business's students' emails, blocking their registration elsewhere, and would control those accounts' resets. Acceptable for the Phase 1 single tenant; Phase 2 needs email verification or an invitation/consent flow before binding accounts to tenants. |
| Session ending on deactivation or reset | Explicit session deletion applies to the `database` session driver (the configured driver). With other drivers, password changes still invalidate other sessions (AuthenticateSession) and membership/account checks run on every request. |
| Existing-account invitations | Out of scope; existing accounts are refused. |
| Tutors cannot manage enrollments or students | By decision (section 4); revisit with the client if tutors other than the owner need it. |
| Tutors see only students with an *active* enrollment | Historical students of their classes appear only in the roster history, not in the student list. |
| One tutor per class | As designed; co-teaching would need a join table. |
| Student-code changes | Allowed for administrators and audited; once examinations exist, consider locking codes that appear on results. |
| Database-level audit protection | Deployment control, as documented for AIT-019/020. |
| Production HTTPS, cookies and CORS | Unverified locally. |

## 12. Independent security review (2026-12-15)

No critical or high findings. Fixed with regression tests
(`tests/Feature/Academics/SecurityReviewRegressionTest.php`, each verified to fail before the fix):
tutor rosters exposed ended enrollments (medium); tutor subject `class_count` counted all
classes (low); activation could re-enable an account disabled for another reason (low);
bidirectional override characters accepted in text fields (low). Also fixed: a per-row role
query in the class list, and deactivation audits now record the actual previous statuses.
Documented instead of changed: email probing and squatting (section 11), import retry
results, the permission seeder requirement for existing databases.

## 13. Final security verification (2026-12-15)

- Enumeration: previews no longer touch global accounts; generic `ACCOUNT_UNAVAILABLE`;
  address-based tenant and actor budget across all account-creation endpoints; audit counts.
- Lifecycle: exclusive-account decision on locked fresh rows; platform-role accounts are never
  disabled or reset by a tenant; only tenant-disabled accounts are restored.
- Imports: lost-response retries return the original result; key reuse with another file refused.
- Isolation: permission caching in `ClassroomAccess` is per request membership; TenantContext is
  cleared after every request and missing context fails closed; role and membership changes
  apply to the next request; every new route is covered by the password-change route audit.
- Frontend: academic query keys include tenant and user; import-time row errors are listed.

Regression tests: `tests/Feature/Academics/AccountProtectionRegressionTest.php` and
`SecurityReviewRegressionTest.php`. Each key protection was removed temporarily and its tests
failed, then the protection was restored.

## 14. Deployment

All seven migrations only create new tables (no existing table or row is altered), so they
are additive for existing development data; rollback drops them children first (verified on
the isolated test database). `AuthorizationSeeder` is idempotent: it upserts permissions,
re-syncs role permissions and leaves role assignments untouched (tested).

Order:

1. `php artisan migrate`
2. `php artisan db:seed --class=AuthorizationSeeder`
3. Verify: `tenant_owner` has `academics.administer`, `student` has `student.classes.view`.
4. Deploy the updated frontend.

## 15. Future examination integration

- Use `ClassroomAccess::scopeClasses()` / `findVisibleClass()` for exam-to-class assignment
  and tutor access; `scopeStudents()` for tutor views of submissions and results.
- Eligibility for an exam: an active `class_students` period in an assigned class, an active
  student and an active membership (all already enforced for access).
- Reference `students.id` and `classes.id` through composite tenant foreign keys; RESTRICT
  deletes keep students, classes and enrollments that results depend on.
- Students are never hard-deleted; deactivation preserves results (BR-014).
