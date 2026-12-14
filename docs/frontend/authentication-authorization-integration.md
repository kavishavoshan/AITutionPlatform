# AI Tuition Platform
# Frontend Authentication and Authorization Integration

Document ID: AIT-DOC-018
Version: 1.0
Task: AIT-018
Date: 2026-12-14
Status: Implemented and verified locally (not yet merged)

Related documents:

- docs/architecture/authentication-authorization.md (backend, AIT-017)
- docs/architecture/multi-tenant-foundation.md (AIT-016)
- docs/frontend/frontend-development-standards.md (AIT-014)

## 1. Overview

AIT-018 connects the Next.js frontend to the AIT-017 Laravel
Sanctum session authentication. It provides:

- Sign-in with CSRF initialization, sign-out and session restoration.
- Tenant selection, tenant switching and backend tenant validation.
- Role-based workspaces for platform_admin, tenant_owner, tutor
  and student.
- Permission-based navigation and reusable permission checks.
- Consistent handling of authentication-related API errors.
- Cache isolation between users and tenants.
- English and Sinhala text for all new screens.

The backend is the authority for authentication and authorization.
Frontend guards only control what the interface shows. Every
protected business operation must still be authorized by the
backend.

Business modules (students, classes, examinations and so on) are
not part of AIT-018. Their navigation entries open clearly marked
"coming soon" placeholders. Dashboards show no business data.

## 2. Folder and component structure

    src/
      app/
        (auth)/login/page.tsx                     Sign-in page
        (workspace)/workspaces/page.tsx           Workspace selection
        platform-admin/layout.tsx                 Platform guard + shell
        platform-admin/page.tsx                   Platform dashboard
        platform-admin/[module]/page.tsx          Platform module placeholder
        t/[tenantSlug]/layout.tsx                 Auth + tenant validation
        t/[tenantSlug]/page.tsx                   Default workspace redirect
        t/[tenantSlug]/[workspace]/layout.tsx     Role guard + shell
        t/[tenantSlug]/[workspace]/page.tsx       Role dashboard
        t/[tenantSlug]/[workspace]/[module]/page.tsx  Module placeholder
      config/env.ts, config/app.ts                Backend URL resolution
      lib/api-client.ts                           Credentialed Axios clients
      lib/auth/
        schemas.ts            Zod contracts for auth responses and the login form
        permissions.ts        Role and permission catalog, permission checks
        workspaces.ts         Workspaces, navigation, post-login destinations
        redirects.ts          Return URL validation and login URL building
        session-cache.ts      Session data and cache clearing helpers
        auth-error-handler.ts Global 401/419 handling
        error-messages.ts     Error -> localized message mapping
      services/auth/auth-service.ts               API calls
      hooks/auth/                                 useSession, useLogin, useLogout,
                                                  useAvailableTenants, useTenantContext,
                                                  useRedirect, useCurrentLocation
      hooks/use-is-hydrated.ts
      providers/auth-session-provider.tsx         Session restore + user-change cleanup
      features/auth/components/                   Guards, login, states, user menu,
                                                  permission gates
      features/workspaces/components/             Dashboards, shells, selection page
      components/layouts/workspace-shell.tsx      Shared responsive workspace layout
      components/common/theme-toggle.tsx          Light/dark toggle
      types/auth.ts                               Types inferred from the schemas

The empty placeholder folders src/app/tutor and src/app/student
were removed. Role workspaces now live under tenant-aware URLs
(/t/[tenantSlug]/tutor and /t/[tenantSlug]/student).

## 3. Sanctum and CSRF integration

Two Axios clients are created in src/lib/api-client.ts with the
same settings:

- apiClient: NEXT_PUBLIC_API_URL (for example
  http://localhost:8000/api/v1).
- backendClient: the Laravel application root, used only for
  GET /sanctum/csrf-cookie.

Both clients use:

- withCredentials: true (the browser sends the HttpOnly session cookie).
- withXSRFToken: true, xsrfCookieName XSRF-TOKEN and xsrfHeaderName
  X-XSRF-TOKEN. Axios copies the readable XSRF-TOKEN cookie into the
  request header, including for cross-origin requests.
- Accept: application/json and X-Requested-With: XMLHttpRequest.

No Authorization header, bearer token or JWT is used. Nothing
related to authentication is written to localStorage or
sessionStorage. The frontend never reads the HttpOnly session cookie.

The application root comes from NEXT_PUBLIC_BACKEND_URL when it is
set. Otherwise it is the origin of NEXT_PUBLIC_API_URL. If the API is
served under a path prefix (for example https://host/backend/api/v1),
NEXT_PUBLIC_BACKEND_URL must be set explicitly. The origin fallback
would drop the prefix.

Sign-in sequence:

1. GET /sanctum/csrf-cookie (sets XSRF-TOKEN).
2. POST /api/v1/auth/login with { email, password } and X-XSRF-TOKEN.
3. The returned profile becomes the session. Private caches are cleared
   first.

The CSRF cookie is requested before every login attempt. Login and
logout are never retried automatically.

## 4. API contracts

All responses use the standard envelope
(success, message, data, meta, errors, request_id). It is checked
by the existing parseApiResponse / normalizeApiError infrastructure.

| Method | Endpoint | data on success |
|---|---|---|
| GET | /sanctum/csrf-cookie | 204, no body |
| POST | /api/v1/auth/login | CurrentUser |
| POST | /api/v1/auth/logout | null |
| GET | /api/v1/auth/me | CurrentUser |
| GET | /api/v1/auth/tenants | TenantMembership[] |
| GET | /api/v1/tenants/{tenantSlug}/auth/context | TenantContext |

CurrentUser (from UserProfileService::profile):

    public_id, name, email, email_verified,
    platform_roles[], platform_permissions[], tenants[]

TenantMembership:

    public_id, name, slug, membership_public_id

TenantContext (from TenantAuthController):

    tenant { public_id, name, slug }, membership_public_id,
    roles[], permissions[]

Validation rules:

- Public identifiers must be ULIDs. Tenant slugs must match the backend
  pattern ^[a-z0-9]+(?:-[a-z0-9]+)*$ and be at most 80 characters.
- Roles and permissions are reduced to the known catalog. Unknown
  values are dropped, so they can never grant access. Platform
  permissions in a tenant context are ignored, and the reverse.
- A malformed membership entry is dropped instead of failing the
  whole profile. Access to that tenant fails closed.
- A tenant context whose slug differs from the requested slug is
  rejected.
- Malformed tenant slugs are rejected without sending a request.

Observed runtime behavior that differs from the backend
documentation:

- Invalid credentials return HTTP 422 with an errors.fields.email
  message, not 401.
- POST /auth/login while already signed in returns 422 ("Please log
  out before signing in again."). The frontend does not rely on this
  message. After any login 422 it revalidates the session with
  /auth/me. Only a confirmed authenticated session is treated as
  "already signed in": the user is told and taken to their workspace.
  Otherwise, or if revalidation fails, the 422 is reported as invalid
  credentials.
- Requests from an origin that is not stateful (not listed in
  SANCTUM_STATEFUL_DOMAINS) return 401 from the auth.stateful middleware.

## 5. Authentication state

The session is a single TanStack Query entry, ["auth", "session"].
No separate state store exists. Its value is:

    { status: "authenticated", user }
    { status: "unauthenticated", reason: "expired" | "signed_out" | null }

useSession() returns one of these statuses: loading,
authenticated, unauthenticated or error.

- Session restoration: AuthSessionProvider mounts the query once.
  All consumers share one /auth/me request.
- Only HTTP 401 from /auth/me means unauthenticated. Network errors,
  malformed responses, 429 and 5xx errors produce the error state
  (with retry). They are never treated as a logout.
- If a background refresh fails, the last confirmed session is kept.
- If a confirmed session later gets 401 from /auth/me, the reason is
  "expired".
- The session is revalidated when the window regains focus (data
  older than 60 seconds), so sign-outs in other tabs are noticed.
- Until hydration finishes, useSession reports loading. The first
  client render then matches the server markup and no hydration
  mismatch occurs.

## 6. Error handling

| Status | Behavior |
|---|---|
| 401 on a private request while signed in | Session ended with reason "expired"; private caches cleared; redirect to /login?returnTo=...&reason=expired |
| 401 on /auth/me | Unauthenticated (guest) |
| 401 on logout | Treated as already signed out |
| 403 | Access denied state; session kept |
| 404 on tenant context | Workspace unavailable state (unknown, suspended, closed or no active membership) |
| 419 | Session revalidated through /auth/me; the failed request is never replayed. Login shows "sign-in session expired, try again" |
| 422 on login | Session revalidated. If authenticated: "already signed in" notice and redirect. Otherwise: "Email address or password is incorrect"; password field cleared |
| 429 | "Too many attempts", with Retry-After seconds when available |
| 5xx / invalid response | Generic server message with the request ID |
| Network / timeout | Connection message; never a logout |

Global 401 and 419 handling lives in
QueryCache/MutationCache.onError (lib/auth/auth-error-handler.ts).
Login and logout opt out with the meta flag skipGlobalAuthHandling
and handle these statuses themselves.

## 7. Logout

useLogout calls POST /auth/logout. Local state is cleared only when
the backend confirms the logout (200) or reports that the session is
already gone (401). Every other failure keeps the user signed in and
shows an honest toast ("You are still signed in"). After a 419 the
session is revalidated. The logout request is not replayed.

## 8. Tenant selection and switching

After sign-in, the destination is chosen as follows:

1. A safe return URL is used if it points to a workspace the user can
   plausibly enter. A tenant URL must match one of the user's
   memberships. A platform URL requires platform_admin.
2. Otherwise, with exactly one entry point (one tenant and no platform
   role, or the platform role and no tenants), that entry point opens
   automatically.
3. Otherwise /workspaces lists the platform workspace (for platform
   administrators) and every tenant from GET /auth/tenants. Users
   without any workspace see a "no workspace available" state with a
   sign-out button.

Every /t/[tenantSlug] route loads GET /tenants/{slug}/auth/context
before rendering any tenant content. The slug in the URL is never
trusted on its own. Switching tenants cancels and removes the
previous tenant's cached business data and its authorization context.
Returning to that tenant fetches the context from the backend again.

## 9. Role-based workspaces

| Workspace | URL | Required role |
|---|---|---|
| Platform | /platform-admin | platform role platform_admin |
| Owner | /t/{slug}/owner | tenant role tenant_owner |
| Tutor | /t/{slug}/tutor | tenant role tutor |
| Student | /t/{slug}/student | tenant role student |

/t/{slug} redirects to the first available workspace, in the order
owner, tutor, student. Users with several roles in a tenant see a
"Your roles" section in the navigation and can switch between them.
Platform administration never grants tenant access. A platform
administrator without a membership gets "workspace unavailable".

Navigation entries and module pages are filtered by backend
permissions:

| Workspace | Module | Permission |
|---|---|---|
| Owner | Tutors and staff | tenant.users.view |
| Owner/Tutor | Students | students.view |
| Owner/Tutor | Classes | classes.view |
| Owner/Tutor | Examinations | examinations.view |
| Owner/Tutor | Marking review | ai_marking.review |
| Owner/Tutor | Results | results.view |
| Owner/Tutor | Reports | reports.view |
| Owner | AI usage | ai_usage.view |
| Owner | Settings | tenant.settings.view |
| Student | My examinations | student.examinations.view |
| Student | Submissions | student.submissions.view |
| Student | My results | student.results.view |
| Student | My reports | student.reports.download |
| Platform | Tuition businesses | platform.tenants.view |
| Platform | Platform usage | platform.usage.view |

## 10. Permission API for future modules

- hasTenantPermission(context, permission) and
  hasPlatformPermission(user, permission) in lib/auth/permissions.ts.
- useTenantPermission(permission) and usePlatformPermission(permission)
  hooks.
- TenantPermissionGate and PlatformPermissionGate components.
- useActiveTenant() returns the backend-validated TenantContext
  inside /t/[tenantSlug].

All checks fail closed. Unknown permissions, a missing tenant context
and cross-scope permissions are all denied.

## 11. Protected routes

- RequireAuth: renders nothing protected until /auth/me confirms the
  session. Guests are redirected once to /login?returnTo=<current
  path>.
- RequireTenantAccess: requires a validated tenant context.
- RequireTenantWorkspace: requires the role for the workspace.
- RequirePlatformAccess: requires platform_admin.
- Module pages check the module's permission again, so typing a
  module URL directly is also checked.
- Return URLs are checked by sanitizeReturnTo. Only same-origin
  relative paths are accepted. Absolute, protocol-relative, backslash
  and control-character URLs, and /login itself, are rejected.
- Authenticated routes are client-rendered. Prerendered HTML contains
  only a loading fallback, so no user data enters server output or
  shared caches. Segments below these guards export
  `instant = false`, because their parent layouts intentionally hold
  them back until access is confirmed.
- Next.js middleware/proxy is not used as a security boundary.

## 12. Cache isolation

- User-scoped query keys include the user's public_id:
  ["auth", "user", userId, ...].
- Business data must use queryKeys.tenant*(tenantPublicId, ...).
- Sign-in, sign-out, expiry and a change of user (for example another
  tab signs in as someone else) cancel and remove all private queries.
  Only ["auth", "session"] and ["system", ...] are kept.
- Queries are cancelled before they are removed, so a response that
  is still in flight cannot refill the cache with private data.
- A pending /auth/me is cancelled when login succeeds, so a pre-login
  401 cannot undo the new session.
- Session generations (lib/auth/session-generation.ts) are advanced
  on every identity change. Each Axios request records the generation
  it started in. A 401 or 419 from a request of an earlier session
  (for example a mutation still in flight across logout and a new
  login) is ignored by the global handler. It cannot end or revalidate
  the newer session.
- Mutations are not cancelled on logout. Business modules must not
  write private data into the cache from mutation callbacks without
  tenant- and user-scoped keys.

## 13. Localization and design

All new text is in src/lib/i18n/messages/en.ts and si.ts, including
validation messages, loading, error and empty states, and navigation.
Backend messages are English only, so they are not shown directly.
Errors are mapped to localized messages instead. The existing Noto Sans
Sinhala font, design tokens (primary #2563EB), light/dark themes
(a new theme toggle) and the PageContainer/PageHeader/state components
are reused. Layouts are responsive. The workspace sidebar becomes a
sheet menu below the lg breakpoint.

## 14. Local environment

Frontend (.env.local, see .env.example):

    NEXT_PUBLIC_APP_NAME="AI Tuition Platform"
    NEXT_PUBLIC_APP_URL=http://localhost:3000
    NEXT_PUBLIC_API_URL=http://localhost:8000/api/v1
    # optional: NEXT_PUBLIC_BACKEND_URL=http://localhost:8000

Backend values required for local sign-in (AIT-017):

    SANCTUM_STATEFUL_DOMAINS=localhost:3000,localhost:3100
    CORS_ALLOWED_ORIGINS=http://localhost:3000,http://localhost:3100
    SESSION_DRIVER=database
    SESSION_DOMAIN=null

Open the frontend at http://localhost:3000 (or :3100). Do not use
127.0.0.1. That origin is not stateful or CORS-allowed, so the
backend answers 401 and sign-in fails.

## 15. Production deployment requirements

None of this has been verified in a production-like environment.
Validate the chosen configuration with real-browser sign-in tests
before release.

HTTPS and secure cookies

- Serve the frontend and API over HTTPS.
- Set SESSION_SECURE_COOKIE=true. The session cookie stays HttpOnly
  (SESSION_HTTP_ONLY=true) and SameSite=Lax.

Same-site deployment

- Sanctum session authentication requires the frontend and API to be
  on the same site (the same registrable domain). With SameSite=Lax,
  the browser does not send the session cookie on cross-site API
  requests.
- Supported shapes include the same origin (the API served under the
  frontend host, for example through a reverse proxy) and sibling
  subdomains of one domain (for example app.<domain> and
  api.<domain>).

CSRF cookie accessibility

- Axios reads the XSRF-TOKEN cookie through document.cookie and sends
  it as X-XSRF-TOKEN. The frontend origin must therefore be able to
  read that cookie.
- Same host (including the same host on different ports, as in local
  development): SESSION_DOMAIN=null works, because cookies are not
  isolated by port.
- Different subdomains: a host-only cookie set by api.<domain> cannot
  be read by app.<domain>. In that case SESSION_DOMAIN must be the
  shared parent domain (.<domain>). Otherwise every state-changing
  request, including login, fails with HTTP 419.
- A shared parent domain is needed only for the subdomain shape, not
  for every deployment.

Security implications of a broad cookie domain

- With SESSION_DOMAIN=.<domain>, the session and XSRF cookies are
  sent to every subdomain of that domain. Any other application on a
  sibling subdomain receives the session cookie and could read or
  overwrite the XSRF cookie.
- Use the narrowest domain that covers only the frontend and API
  hosts. Do not host untrusted or user-controlled content on
  subdomains within the cookie scope. Prefer the same-origin shape
  where possible.

Sanctum stateful domains and credentialed CORS

- SANCTUM_STATEFUL_DOMAINS must list the exact frontend host, with
  the port if one is used (for example app.<domain>). Requests from
  other origins are not treated as stateful and receive 401.
- CORS_ALLOWED_ORIGINS must list the exact frontend origins
  (scheme + host + port). Wildcards cannot be used with credentials,
  and supports_credentials must stay true (config/cors.php).
- CORS must keep exposing Retry-After and X-Request-ID. The frontend
  uses them for rate-limit and support messages.

Host name consistency

- Browsers treat localhost and 127.0.0.1 as different hosts for
  cookies, CORS and Sanctum stateful matching. Use one form
  consistently in APP_URL, NEXT_PUBLIC_API_URL,
  SANCTUM_STATEFUL_DOMAINS and CORS_ALLOWED_ORIGINS, and in the
  browser address bar. The local configuration uses localhost
  throughout. Opening http://127.0.0.1:3000 makes sign-in fail with
  401.

Frontend configuration

- Set NEXT_PUBLIC_API_URL to the public API base URL. Set
  NEXT_PUBLIC_BACKEND_URL if the Laravel root is not the origin of
  that URL (for example, the API is served under a path prefix).

## 16. Testing strategy

- Unit and component tests (Vitest + Testing Library), in
  tests/unit/auth: schemas, permissions, redirects, workspaces,
  the Axios service layer (requests captured by a custom adapter),
  session state transitions, login/logout, global error handling,
  cache isolation, guards, dashboards, workspace selection, English
  and Sinhala UI, and regressions from the AIT-018 review.
- Mocked browser tests (Playwright), in tests/e2e/auth.spec.ts.
  tests/e2e/support/mock-backend.ts simulates the backend in the
  browser. These tests check routing, guards, the XSRF header,
  UI states, Sinhala and mobile layout. They do not prove real
  Sanctum, CORS or cookie behavior.
- Real-backend browser tests (Playwright), in
  tests/e2e/integration/real-backend.spec.ts. Nothing is mocked; they
  need a running Laravel backend at http://localhost:8000 and
  temporary accounts described in a JSON file:

      E2E_REAL_BACKEND_STATE=/path/to/accounts.json \
        npx playwright test tests/e2e/integration --workers=1

  They are skipped when E2E_REAL_BACKEND_STATE is not set, which
  includes CI. Never point them at production. Create the temporary
  accounts in an isolated database and delete them afterwards.

## 17. Verification results (2026-12-14, local, release-correction round)

- ESLint, TypeScript, Prettier (format:check) and the production
  build: passed.
- Unit tests: 22 files, 222 tests passed (166 AIT-018 tests in 11
  files). V8 coverage for all files: 91.9% statements, 86.31%
  branches, 88.65% functions, 91.96% lines.
- Mocked Playwright tests: 16 passed (15 AIT-018 tests and the
  existing homepage test). The 5 real-backend tests were skipped,
  as designed.
- Real-backend Playwright tests: 5 passed. Setup: a production build
  of the frontend, the Laravel backend on the isolated
  ai_tuition_test database, and temporary accounts that were removed
  afterwards. Covered: login, HttpOnly session cookie, restoration
  after refresh, logout, rejection of the old session after logout,
  invalid credentials, multi-tenant selection and switching, multiple
  roles, a suspended tenant, a forbidden role workspace, platform
  administrator separation, and server-side session loss.
- Laravel regression suite: 215 tests passed (489 assertions).
- OpenAPI (Redocly CLI 2.91 lint): valid. Only the 5 warnings that
  existed before this task remain.
- npm audit: 0 vulnerabilities.
- No backend code was changed.

## 18. Known limitations

- Production cookie, domain and HTTPS configuration is not verified
  (section 15).
- Session lifetime is enforced only by the backend. There is no idle
  timeout warning on the frontend.
- On a cold dev server, the first post-login navigation can take
  several seconds while routes compile. E2E navigation assertions
  allow for this.
- Visual accessibility and responsive audits beyond automated checks
  have not been done.
- Password change and reset, registration, email verification and
  user/role management are out of scope (backend not available).

## 18a. Forced password change (AIT-020)

`must_change_password` is part of the current-user profile. If it is
true, RequireAuth redirects every protected route to
`/change-password?returnTo=...`. After a successful change the session
is revalidated and the user continues to the return URL. A 403
`PASSWORD_CHANGE_REQUIRED` from any API also triggers session
revalidation. The page is also available from the user menu.

## 19. Guidance for business modules

- Add a route under /t/[tenantSlug]/[workspace]/<module>. It then
  inherits the authentication, tenant and role guards. Replace the
  placeholder by adding a dedicated route segment for the module.
- Keep the module entry in TENANT_WORKSPACE_MODULES so navigation and
  the direct-URL permission check stay consistent.
- Get the tenant from useActiveTenant(). Build query keys with
  queryKeys.tenantResource*(context.tenant.public_id, ...).
- Use TenantPermissionGate or useTenantPermission to show or hide
  actions. The backend endpoint must still enforce the same
  permission and check resource ownership.
- Use the shared apiClient. It already handles credentials, CSRF and
  global 401/419 handling. Do not retry state-changing mutations
  automatically.
- Build tenant mutations with `useTenantMutation`
  (src/hooks/tenant-admin/use-tenant-mutation.ts). It binds the request
  and its cache writes to the tenant that was active when the mutation
  started, and skips cache writes after a session change.
- For paginated lists use `parsePaginatedApiResponse` and
  `DataPagination`. Use a dedicated route segment with
  `TenantModuleGate` for each module page.
