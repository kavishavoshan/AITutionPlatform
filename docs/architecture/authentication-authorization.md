# Authentication and Authorization Architecture

## 1. Document Information

- Project: AI Tuition Platform
- Task: AIT-017
- Version: 1.0
- Date: 2026-12-14
- Status: Backend implementation verified locally

## 2. Technology Stack

- Laravel 13
- Laravel Sanctum 4
- MySQL 8.4
- Next.js
- TypeScript
- Axios
- TanStack Query

## 3. Authentication Architecture

The platform uses first-party session-based authentication
through Laravel Sanctum.

Authentication sessions are stored in MySQL.

The browser receives an encrypted HttpOnly session cookie.
Bearer tokens are not accepted by the first-party
authentication endpoints.

Authentication tokens must not be stored in localStorage
or sessionStorage.

## 4. Authentication Flow

1. Frontend requests the Sanctum CSRF cookie.
2. Frontend submits email and password.
3. Backend validates the request and credentials.
4. Backend verifies the user account is active.
5. Backend regenerates the session.
6. Backend returns the authenticated user profile.
7. Frontend retrieves available tenants.
8. User selects an authorized tenant.
9. Frontend retrieves tenant context and permissions.
10. Frontend displays the appropriate application interface.

## 5. Authentication APIs

| Method | Endpoint | Purpose |
|---|---|---|
| GET | /sanctum/csrf-cookie | Initialize CSRF protection |
| POST | /api/v1/auth/login | Authenticate user |
| POST | /api/v1/auth/logout | Invalidate session |
| GET | /api/v1/auth/me | Retrieve current profile |
| GET | /api/v1/auth/tenants | Retrieve available tenants |
| GET | /api/v1/tenants/{tenantSlug}/auth/context | Retrieve tenant context |
| PUT | /api/v1/auth/password | Change own password (AIT-020) |

## 6. Role-Based Access Control

Authorization is separated into platform and tenant scopes.

| Role | Scope | Permissions |
|---|---|---:|
| platform_admin | Platform | 3 |
| tenant_owner | Tenant | 23 |
| tutor | Tenant | 16 |
| student | Tenant | 6 |

The authorization catalog contains 32 unique permissions
and 48 role-permission mappings.

AIT-021/022 added `academics.administer` (tenant owners: tenant-wide
student, subject, class, tutor-assignment and enrollment administration)
and `student.classes.view` (students: own classes). Tutors keep
`students.*` and `classes.*`, but `ClassroomAccess` limits them to their
assigned classes and those classes' actively enrolled students; see
docs/architecture/student-classroom-management.md. Existing databases must
re-run `AuthorizationSeeder` to receive the new permissions.

AIT-023..025 add no permissions: examinations use `examinations.view/manage`,
marking schemes `marking_schemes.view/manage/approve`, always combined with
classroom access (docs/architecture/examination-marking-schemes.md).

A user may belong to multiple tenants and have different
roles in each tenant.

Platform administrators do not automatically receive
access to tenant resources.

## 7. Authorization Database

Authorization tables:

- roles
- permissions
- role_permissions
- role_assignments
- platform_role_assignments

Tenant role assignments are linked to tenant memberships.

Composite foreign keys prevent role assignments from
referencing memberships belonging to another tenant.

Platform role assignments are independent of tenant roles.

## 8. Tenant Owner Provisioning

Tenant provisioning creates the following records
inside a database transaction:

- Tenant
- Tenant settings
- Initial tenant membership
- Tenant owner role assignment

Provisioning fails and rolls back if the required
authorization role is unavailable.

## 9. Middleware

Authentication middleware:

- auth.stateful
- auth:sanctum
- auth.session-only
- auth.active

Authorization middleware:

- tenant
- permission.tenant
- permission.platform

Tenant resolution must occur before tenant-dependent
permission checks and resource model binding.

Tenant context must be cleared after request completion.

## 10. Tenant Isolation

Tenant identity is resolved from the requested tenant slug,
authenticated user and active membership.

Tenant IDs supplied by clients must not be trusted.

Inactive users, disabled memberships and inaccessible
tenants are rejected.

Tenant permissions are evaluated against the current
authorized membership.

Tenant-scoped queries do not replace resource ownership
checks or authorization policies.

Raw queries, bulk operations and unscoped model operations
require explicit tenant isolation controls.

## 11. Permission Enforcement

The backend is the authoritative permission enforcement layer.

Frontend permission checks are used only for interface
visibility and navigation.

Every protected business operation must independently
validate the required permission.

Student-facing operations must additionally verify
individual student resource ownership.

Role assignment services are trusted internal services.
Any future public role management endpoint must authorize
the acting user before invoking these services.

## 12. Session Security

- Database-backed sessions
- Encrypted session cookies
- HttpOnly authentication cookie
- SameSite=Lax
- CSRF validation
- Session regeneration during login
- Session invalidation during logout
- Active account verification
- Explicit trusted CORS origins

Production environments must enable HTTPS and secure cookies.

## 12a. Passwords and Forced Password Change (AIT-020)

Password policy: 12 to 1024 characters with uppercase and lowercase
letters and a number (`Password::defaults()`).

Accounts created by tenant owners receive a one-time temporary password
and `must_change_password = true`. The `auth.password-current`
middleware rejects tenant context, tenant administration, tenant
listing and platform routes with 403 `PASSWORD_CHANGE_REQUIRED` until
the password is changed. Only `/auth/me`, `/auth/logout` and
`/auth/password` remain available.

Changing the password regenerates the session and ends the user's
other database sessions. See
docs/architecture/tenant-user-management.md.

## 13. Rate Limiting

Login requests are limited to:

- 30 requests per minute per IP address
- 5 requests per minute per normalized email and IP

Authenticated API requests use the configured
authenticated-user rate limit.

Password changes are limited to 6 requests per minute per user.
Tenant account creation (users and single student registration) is
limited to 10 requests per minute per user and 60 per hour per tenant.
Student CSV preview and import share 10 per minute per user and 30 per
hour per tenant. Student temporary-password issuance is limited to 30 per
minute per user and 400 per hour per tenant.
Every check of a new email address against global accounts (student
registration, CSV import execution, tutor/owner creation) also consumes an
address-based budget: 1000 per tenant and 600 per user per day
(`EmailCheckBudget`, 429 `EMAIL_CHECK_LIMIT`).

Rate-limited requests return HTTP 429.

## 14. Error Handling

| HTTP Status | Meaning |
|---|---|
| 401 | Authentication required (no session, inactive user, untrusted origin or bearer token) |
| 403 | Access denied |
| 404 | Resource or accessible tenant not found |
| 419 | Session expired or CSRF token invalid |
| 422 | Validation failure, invalid login credentials, or login attempted while already authenticated |
| 429 | Rate limit exceeded |
| 500 | Unexpected server error |

Login failures are returned as HTTP 422 with errors.code
VALIDATION_ERROR and a message in errors.fields.email:
"The provided credentials are invalid." for wrong credentials
or an inactive account, and "Please log out before signing in
again." when the session is already authenticated.

API errors use the standard response envelope:

- success
- message
- data
- meta
- errors
- request_id

## 15. Frontend Integration Requirements

The frontend must:

- Enable Axios withCredentials.
- Enable Axios withXSRFToken.
- Initialize CSRF before login.
- Use the current-user endpoint to restore authentication.
- Retrieve tenant context before accessing tenant pages.
- Clear tenant-specific query caches when switching tenants.
- Clear authentication and tenant state after logout.
- Handle HTTP 401, 403, 404, 419, 422 and 429.
- Avoid storing authentication credentials in browser storage.
- Avoid automatic retries of authentication mutations.

Frontend route guards are not a replacement for backend
authorization.

## 16. Local Environment

Frontend:

http://localhost:3000

Backend:

http://localhost:8000

Stateful domains:

localhost:3000,localhost:3100

Allowed CORS origins:

http://localhost:3000,http://localhost:3100

Session configuration:

SESSION_DRIVER=database
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=false
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
SESSION_ENCRYPT=true
SESSION_COOKIE=ai_tuition_session

## 17. Production Deployment Requirements

- HTTPS for frontend and backend.
- Explicit production CORS origins.
- Correct Sanctum stateful domains.
- Secure authentication cookies.
- Frontend and backend hosted under the same site.
- Correct session cookie domain configuration.
- Protected application encryption key.
- Shared session storage when horizontally scaling.
- Appropriate reverse proxy and trusted proxy configuration.
- Authorization catalog seeded before tenant provisioning.
- No default or demonstration production accounts.

Production configuration must be validated using real
browser authentication tests before release.

## 18. Authorization Catalog Initialization

After database migrations, execute:

php artisan db:seed --class=AuthorizationSeeder

The authorization seeder initializes system roles and
permissions without creating privileged user accounts.

The catalog is required before tenant provisioning.

## 19. Verification Results

Local verification completed on 2026-12-14:

- Automated tests: 215 passed
- Assertions: 489
- Randomized regression suite: passed
- Permission middleware tests: 15 passed
- Laravel Pint: 114 files passed
- Real HTTP smoke checks: 12 passed
- Temporary authentication test records: removed

HTTP verification covered CSRF, CORS, login, session
persistence, tenant context, logout and old-session rejection.

These results do not constitute a comprehensive security
audit or production readiness certification.

## 20. Outstanding Scope

The following items are not completed by the current
backend implementation:

- Frontend authentication integration: implemented in AIT-018
  (docs/frontend/authentication-authorization-integration.md)
- Browser-based end-to-end authentication tests: implemented in
  AIT-018 (mocked and local real-backend suites)
- Password change and password reset workflows
- Public tutor registration
- Email verification workflow
- Administrative user and role management APIs
- Production HTTPS and session configuration
- Business-resource ownership policies
- GitHub CI verification and pull request merge

Public self-registration belongs to the commercial SaaS phase.

## 21. Conclusion

AIT-017 establishes the backend authentication and
authorization foundation for the initial tuition deployment
and future multi-tenant SaaS expansion.

Backend implementation is locally verified.
Frontend integration was completed and verified locally in AIT-018.
Production release validation remains outstanding.
