# AI Tuition Platform
# Tenant Settings, Tutor and User Management

Document ID: AIT-DOC-019
Version: 1.0
Tasks: AIT-019 (tenant settings and management), AIT-020 (tutor and user management)
Date: 2026-12-15
Status: Implemented and verified locally (not yet merged)

Related documents:

- docs/architecture/authentication-authorization.md (AIT-017)
- docs/frontend/authentication-authorization-integration.md (AIT-018)
- docs/architecture/multi-tenant-foundation.md (AIT-016)
- docs/database/database-architecture.md (AIT-010)
- docs/api/openapi.yaml (contracts for every endpoint below)

## 1. Scope

| Area | Status |
|---|---|
| Tenant profile, contact details, language, time zone | Implemented |
| Basic branding (brand colour, tagline) | Implemented. Logo upload deferred until private file storage exists |
| Result publication preferences | Implemented (preference only; see section 4) |
| Answer sheet upload limits | Implemented (within platform maximums) |
| Tenant user listing, search, filters, pagination | Implemented |
| Tutor and owner account creation | Implemented (temporary password and enforced change) |
| Tutor profiles | Implemented |
| Role assignment and removal (owner, tutor) | Implemented |
| Membership enable/disable | Implemented |
| Self-service password change | Implemented (required by the account creation workflow) |
| Audit of administrative actions | Implemented (minimal audit_logs) |
| Platform administrator tenant overview | Implemented (read-only, SRS ADM-001) |
| Associating existing accounts with another tenant | Deferred: requires an invitation/consent workflow |
| Student account creation and student roles | Deferred to the student module (requires the students table, SRS STU-001) |
| Tenant lifecycle (suspend, close, provision) in the UI | Deferred: not in Phase 1 scope |
| Email invitations, password reset | Deferred |

## 2. Database changes

All migrations are additive. No existing table was recreated.

| Migration | Change |
|---|---|
| 2026_12_15_090000 | tenant_settings: description TEXT?, contact_email S(254)?, contact_phone S(30)?, brand_primary_color S(7)? (ASCII), brand_tagline S(150)? |
| 2026_12_15_090100 | users: must_change_password BOOLEAN (default false), password_changed_at DATETIME(6)? |
| 2026_12_15_090200 | tutor_profiles: tenant_id, membership_id, display_name S(150), contact_phone S(30)?, bio TEXT?; composite FK (tenant_id, membership_id) to tenant_memberships(tenant_id, id); UNIQUE(tenant_id, membership_id); UNIQUE(tenant_id, id) |
| 2026_12_15_090300 | audit_logs as specified in database architecture section 13: append-only (no updated_at); composite FK for actor_membership_id; indexes (tenant_id, occurred_at) and (tenant_id, resource_type, resource_public_id) |

Notes:

- The new profile and branding fields live on tenant_settings, which is
  owned by the tenant. tenants keeps only platform-controlled lifecycle
  fields (slug, status, activated_at). The tenant name stays on tenants
  and is editable by owners.
- tenants.timezone and tenant_settings.timezone are updated together.
- tutor_profiles.contact_phone and bio are minimal extensions of the
  approved display_name column. The table holds no credentials.
- Models: TutorProfile and AuditLog use BelongsToTenant. AuditLog refuses
  model updates and deletes.

## 3. Backend modules

| Module | Classes |
|---|---|
| Tenant | TenantSettingsService, TenantSettingsController, UpdateTenantSettingsRequest, UploadLimits, PlatformTenantService, PlatformTenantController, ListPlatformTenantsRequest |
| User | TenantUserService, TenantUserController, list/create/profile/disable requests |
| Auth | PasswordController, ChangePasswordRequest, EnsurePasswordIsCurrent middleware (auth.password-current), TemporaryPassword, RoleAssignmentService::removeTenantRole |
| Support | AuditLogger |

Password policy (`Password::defaults()`): at least 12 characters, at most
1024, mixed case and at least one number.

## 4. Tenant settings (AIT-019)

GET and PATCH /api/v1/tenants/{tenantSlug}/settings. These require
tenant.settings.view and tenant.settings.manage respectively.

- PATCH accepts any subset of the sections profile, preferences,
  branding, publication and upload_limits. Each section accepts only its
  listed keys. slug, status, tenant_id, activated_at and retention_policy
  are rejected with 422.
- Upload limits must stay within the platform maximums: 10 MB per file,
  10 pages, and the file types PDF, JPEG, PNG and WebP. Tenants can be
  stricter, never looser.
- Publication: automatic_enabled can be true only in automatic mode.
  Switching to manual mode disables it.
  These settings are preferences only. TenantSetting::allowsAutomaticPublication()
  is a precondition. The future publication service must still enforce
  the AI verification, discrepancy and uncertainty gates (SRS VER-*,
  AC-007). A setting never bypasses them. The pilot default stays manual.
- Updates run in one transaction with row locks. Changes are audited as
  tenant.settings.updated. Contact email and phone are recorded by field
  name only, never by value.

## 5. User and tutor management (AIT-020)

Endpoints under /api/v1/tenants/{tenantSlug}/users. Reading requires
tenant.users.view. Every change requires tenant.users.manage. In the
current catalog only tenant_owner holds these permissions.

| Operation | Endpoint |
|---|---|
| List, search, filter (role, status), paginate | GET /users |
| Detail (tutor details = detail of a tutor) | GET /users/{membershipPublicId} |
| Create tutor or owner account | POST /users |
| Update tutor profile | PATCH /users/{id}/profile |
| Assign / remove role | PUT / DELETE /users/{id}/roles/{role} |
| Disable / enable membership | POST /users/{id}/disable, /enable |

Tutor listing is `GET /users?role=tutor`.

### 5.1 Role rules

- Only tenant_owner and tutor can be assigned or removed. student,
  platform_admin and unknown roles return 422 ROLE_NOT_ASSIGNABLE. The
  role is validated again in the service, so role values from the client
  are never trusted.
- Platform role assignments are never read or changed by tenant
  endpoints.
- Memberships that hold the student role cannot receive or lose staff
  roles (409 STUDENT_MEMBERSHIP). Student roles belong to the student
  module.
- An owner cannot remove their own owner role
  (409 SELF_DEMOTION_NOT_ALLOWED) or disable their own membership
  (409 SELF_DISABLE_NOT_ALLOWED).
- The last active owner cannot be demoted or disabled (409 LAST_OWNER).
  A member must keep at least one role (409 LAST_ROLE). Roles can only be
  assigned to active members (409 MEMBERSHIP_INACTIVE).
- Concurrency: every administrative change uses the same locking order:
  the tenants row, then the acting membership, then the target rows.
  This covers settings updates, account creation, profile updates, role
  changes and enable/disable. Under the lock, ActorAuthorization checks
  again that the acting membership and account are still active, have
  no pending password change, and still hold the required permission
  (tenant.users.manage or tenant.settings.manage). Only then are the
  rules applied. If two owners act on each other at the same time, the
  later request is refused (403) instead of leaving the tenant without
  an owner.
- Duplicate accounts: users.email is unique with a case-insensitive
  collation. If two creations for the same address race, the database
  constraint rejects the second one, and the service returns 409
  ACCOUNT_EXISTS after a full rollback.
- Disabling affects only the membership in this tenant. The global
  account and memberships in other tenants are unchanged.

### 5.2 Account creation workflow (Phase 1)

1. The owner submits name, email and role (tutor or tenant_owner).
   Phone and profile information are optional.
2. In one transaction the server:
   - creates the global user with a cryptographically random temporary
     password (`Str::password`, checked against the policy) and
     must_change_password = true;
   - creates an active membership;
   - assigns the role through RoleAssignmentService;
   - creates the tutor profile;
   - writes the tenant.user.created audit entry.
3. The response returns the temporary password exactly once
   (`Cache-Control: no-store`). It is stored only as a hash, is never
   logged, and is not written to the audit log. The UI shows it once and
   drops it when the dialog closes or unmounts.
4. The owner gives the password to the person through a secure channel.
5. Until the password is changed, the backend auth.password-current
   middleware rejects every authenticated API route with 403
   PASSWORD_CHANGE_REQUIRED. It reads the flag from the database on each
   request, so a requirement set on an existing session applies
   immediately. Only `GET /auth/me`, `POST /auth/logout` and
   `PUT /auth/password` are exempt. A route-audit test fails if any other
   authenticated route lacks the middleware. The frontend also sends the
   user to /change-password, but that redirect is only for usability.
6. PUT /auth/password:
   - requires an authenticated, active account (a disabled account's
     session is rejected with 401);
   - re-verifies the current password against the database row while
     holding a lock on it, so of two concurrent changes using the same
     current password only one succeeds;
   - applies the policy and clears the flag;
   - regenerates the session identifier and the CSRF token;
   - ends the user's other database sessions. Sanctum's
     AuthenticateSession also invalidates any other session whose stored
     password hash no longer matches.

Existing accounts are never claimed or modified:

- An email already used by any account returns 409 ACCOUNT_EXISTS, or
  409 MEMBER_EXISTS if that account is already in this tenant.
- Adding an existing account to another tenant needs an invitation and
  consent workflow. It is deferred.
- Known trade-off: the 409 tells an owner that an email address is
  registered. This is limited by a dedicated rate limit (10 per minute
  per user, 60 per hour per tenant), and refused attempts are audited as
  tenant.user.create_refused (code and role only, no email). An
  invitation flow with uniform responses would remove the signal.

### 5.3 Tutor profiles and global accounts

The name shown inside a tenant is tutor_profiles.display_name. Tenant
endpoints never change users.name, users.email or the password. A tenant
therefore cannot change how a person appears in other tenants.

## 6. Platform administration

GET /api/v1/platform/tenants (search, status, pagination) and
GET /api/v1/platform/tenants/{tenantPublicId}. Both require the platform
permission platform.tenants.view. They return lifecycle metadata, a
settings summary and aggregate role counts only. They return no member
names, emails or business data, and no tenant context is created.
Platform administration grants no tenant access (tenant routes still
require an active membership).

## 7. Audit

AuditLogger writes audit_logs entries with:

- actor user and membership;
- action;
- resource type and public id;
- correlation id (the request id);
- safe_changes;
- optional reason;
- occurrence time.

Recorded actions:

- tenant.settings.updated
- tenant.user.created
- tenant.user.create_refused
- tenant.tutor_profile.updated
- tenant.role.assigned
- tenant.role.removed
- tenant.membership.disabled
- tenant.membership.enabled

The following are never recorded: passwords, temporary passwords,
tokens, cookies, API keys and personal field values. Personal fields are
recorded by name only. The free-text disable reason (at most 500
characters) is stored as entered. Administrators should not put personal
data in it.

Append-only enforcement:

- **Application:** there is no API that updates or deletes audit
  records. The AuditLog model refuses updates and deletes. Business
  changes and their audit records are written in the same transaction,
  so they commit or roll back together. The exception is refused
  account-creation attempts, which are deliberately recorded after the
  rollback, with no email address.
- **Database: deferred to deployment.** Query-builder or raw SQL
  statements can still modify the table, so the database must enforce
  append-only behaviour in production.

Option A: database privileges (recommended).

- The runtime application account needs SELECT and INSERT on audit_logs
  only.
- MySQL privileges are additive. A table-level grant cannot take away an
  UPDATE or DELETE that was granted at database level
  (`GRANT ALL ON ai_tuition.* ...`), and such a grant overrides the
  intended restriction.
- The runtime account must therefore not hold database-wide UPDATE or
  DELETE. Grant UPDATE and DELETE per table, on every table except
  audit_logs.
- Run migrations with a separate deployment account that holds the DDL
  privileges.

Option B: BEFORE UPDATE and BEFORE DELETE triggers that SIGNAL an error.

- Creating triggers requires the TRIGGER privilege on the table.
- Additional requirements depend on server configuration. With binary
  logging enabled and `log_bin_trust_function_creators` disabled, MySQL
  requires additional privileges, such as SUPER, or a configuration
  change.
- This was observed on the local test server (error 1419), so the
  triggers were not added to the migrations.
- A DBA can create them during deployment. Triggers do not stop an
  account that can drop or alter the table, so combine them with
  Option A.

These settings were not changed in this task.

Security events (sign-ins, password changes) belong to the
security_events table, which is not implemented yet.

## 8. Frontend

Routes:

| Route | Page | Gate |
|---|---|---|
| /t/{slug}/owner/settings | Tenant settings (profile, branding, language and time zone, publication, uploads, read-only platform information) | tenant.settings.view; editing needs tenant.settings.manage |
| /t/{slug}/owner/tutors | Tutors and staff: search, role and status filters, pagination, create dialog | tenant.users.view; creating needs tenant.users.manage |
| /t/{slug}/owner/tutors/{membershipId} | User detail: account, tutor profile, roles, membership (confirmations for every sensitive action) | tenant.users.view / manage |
| /platform-admin/tenants, /platform-admin/tenants/{id} | Read-only tenant overview | platform.tenants.view |
| /change-password | Password change (forced for temporary passwords; also in the user menu) | Signed in |

How the frontend is built:

- **Page gates:** these dedicated routes replace the module placeholders.
  TenantModuleGate and PlatformModuleGate check that the module belongs to
  the workspace and that the backend-provided permission is present. This
  covers direct URL access too.
- **Mutations:** useTenantMutation binds every tenant mutation to the
  tenant that was active when mutate() was called. The tenant travels in
  the mutation variables, so switching tenant while a request is pending
  can neither send the request to another tenant nor write the response
  into another tenant's cache. Cache writes are also skipped when the
  session generation has changed.
- **Callbacks:** tenant mutations are started with
  `mutate(input, callbacks)`. The callbacks (success notifications, and
  showing the temporary password) run only while the calling component
  is still mounted and the session is unchanged. A late response after
  logout, a user switch or a tenant switch therefore cannot show a
  misleading notification or reveal a temporary password in another
  session.
- **Secrets in memory:**
  - The hooks never expose mutation response data.
  - The password change and account creation mutations use gcTime 0, so
    passwords and temporary passwords leave the cache when the component
    unmounts.
  - Neither is ever written to browser storage.
- **Language:** all text is in English and Sinhala. Backend validation
  messages are mapped to localized messages instead of being shown
  directly.

## 9. Tests (2026-12-15, local, final verification)

| Suite | Result |
|---|---|
| Laravel (full) | 279 passed, 969 assertions (64 tenant management tests, 480 assertions) |
| Frontend unit and component (Vitest) | 276 passed in 27 files (54 new across 5 files); coverage 90.64% statements, 81.88% branches |
| Playwright, mocked backend | 21 passed (5 new tenant administration journeys) |
| Playwright, real backend (isolated ai_tuition_test database, temporary accounts removed afterwards) | 10 passed (5 new: settings persistence, account creation, forced password change, duplicate refusal, disable/enable, self-protection, student denial, platform overview) |

Backend tests cover:

- settings retrieval, updates, validation and rejection of
  platform-controlled fields;
- permission enforcement and cross-tenant denial;
- creation, duplicate and existing-account handling, and rollback;
- temporary password hashing and absence from logs;
- the forced password change;
- search, filters and pagination;
- the role whitelist and platform role isolation;
- self-protection, last-owner and stale-actor race rules;
- membership isolation across tenants;
- audit content;
- schema constraints;
- the rate limit;
- an audit of all registered routes for the password-change guard;
- a newly imposed password-change requirement on an existing session;
- stale disabled-account sessions;
- session ID and CSRF token rotation;
- concurrent password changes;
- stale-actor checks for settings and profiles;
- case-insensitive email uniqueness.

## 9a. Student memberships (AIT-021 update)

Student accounts are created and managed by the student module
(docs/architecture/student-classroom-management.md). Since AIT-021 the users
API also refuses disabling or enabling a student membership (409
`STUDENT_MEMBERSHIP`), in addition to role changes, so student status and
membership status always change together. Tutor and owner account creation also
consumes the tenant's address-based account-check budget (AIT-021,
`EmailCheckBudget`), so it cannot be used to bypass the student import limits. The user detail page shows a
notice linking to the Students page instead of staff actions.

## 10. Known limitations and deferred work

| Item | Status |
|---|---|
| Email enumeration | Residual risk. Account creation tells an owner whether an email address is registered. Mitigated by rate limits (10 per minute per user, 60 per hour per tenant) and auditing of refused attempts without the email. Removing it requires an invitation flow with uniform responses |
| Temporary password delivery | Manual: the owner passes it on securely. There is no email delivery |
| Password recovery (self-service reset) | Not implemented. Must be delivered before production onboarding of real users |
| Adding existing accounts to another tenant | Deferred until an invitation and consent workflow exists. Not implemented as a shortcut |
| Student accounts, roles and activation | Deferred to the student management module (requires the students table) |
| Logo upload | Deferred until private file storage exists |
| Dynamic branding (applying the brand colour to the workspace theme) | Deferred. The colour is stored and previewed only |
| Database-level audit log protection | Deferred to deployment (section 7) |
| Production HTTPS and cookie configuration | Unverified (see the AIT-018 integration document) |
| Platform tenant lifecycle (suspend, close, provision) | Deferred, not Phase 1 scope |
