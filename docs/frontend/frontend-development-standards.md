# AI Tuition Platform
# Frontend Development Standards

Document ID: AIT-DOC-007
Version: 1.0
Task: AIT-014
Date: 2026-12-14
Status: Development baseline

## 1. Purpose

This document defines the frontend development standards for
the AI Tuition Platform.

The standards apply to both the single-tutor Phase 1 system
and the future multi-tenant Phase 2 SaaS platform.

All future frontend modules must follow these conventions.

## 2. Technology Stack

- Next.js 16.5.1
- React 19.3.1
- TypeScript
- Tailwind CSS 4
- shadcn/ui with Base UI
- TanStack Query
- Axios
- React Hook Form
- Zod
- Lucide React
- next-themes
- Sonner
- Vitest
- React Testing Library
- Playwright
- ESLint
- Prettier

Package versions are maintained in package.json and
package-lock.json.

## 3. Architecture Principles

- Feature-oriented frontend architecture.
- Reusable components and shared infrastructure.
- Strict TypeScript contracts.
- Server Components by default where appropriate.
- Client Components for interactive functionality.
- Separation of presentation and API communication.
- Mobile-first responsive design.
- Tenant-aware data management.
- English and Sinhala language support.
- Secure handling of student information.

## 4. Directory Structure

    frontend/
      src/
        app/
          (auth)/login/
          (workspace)/workspaces/
          platform-admin/
          t/[tenantSlug]/[workspace]/
        components/
          common/
            pagination/
            states/
          forms/
          layouts/
          ui/
        config/
        constants/
        features/
        hooks/
        lib/
          api/
          i18n/
          validation/
        providers/
        services/
        types/
      tests/
        unit/
        e2e/

Business logic should be organized within feature modules.

Shared functionality should not be duplicated across features.

## 5. Naming Conventions

- File names: kebab-case.
- React components: PascalCase.
- React hooks: camelCase with use prefix.
- Functions and variables: camelCase.
- Constants: UPPER_SNAKE_CASE where appropriate.
- Interfaces and types: PascalCase.
- API response properties: preserve backend snake_case.

Avoid unclear abbreviations and unnecessary generic names.

## 6. API Communication

All HTTP communication must use the centralized Axios client.

Business components must not construct independent HTTP
clients or hardcode API base URLs.

API service functions are responsible for:

- Endpoint selection.
- Request parameter preparation.
- Response schema validation.
- Returning typed application data.

The configured API version is v1.

The frontend follows the backend API response contract:

- success
- message
- data
- meta
- errors
- request_id

Backend API reference:

    docs/api/openapi.yaml

Backend standards:

    docs/api/backend-development-standards.md

## 7. Runtime API Validation

API responses must be validated at runtime using Zod.

TypeScript assertions alone are insufficient because external
HTTP responses are not guaranteed to match TypeScript types.

Malformed responses must produce a normalized application
error.

Valid request identifiers should be preserved when possible.

## 8. Error Handling

All API errors must use the centralized ApiError abstraction.

Supported error categories include:

- Authentication failures.
- Authorization failures.
- Validation failures.
- Rate limiting.
- Network failures.
- Request timeouts.
- Request cancellation.
- Invalid API responses.
- Internal server failures.

Internal diagnostics must not be displayed to users.

Request identifiers may be displayed for support purposes.

Cancelled requests should not produce unnecessary error
notifications.

## 9. Server State Management

TanStack Query is the standard server-state management library.

Use queries for data retrieval and mutations for changes.

Query keys must identify:

- Tenant context where applicable.
- Resource type.
- Resource identifier.
- Pagination parameters.
- Search and filter parameters.

Do not use shared tenant-independent query keys for private
tenant resources.

Authentication and tenant changes must clear or invalidate
private cached information as appropriate.

Authentication and tenant cache lifecycle is implemented (AIT-018).
Tenant-scoped mutations must use `useTenantMutation` so requests and
cache writes stay bound to the tenant and session in which they started
(AIT-019/020).

Mutations whose variables or results contain secrets (passwords,
temporary passwords) must use `gcTime: 0`.

## 10. Form Development

React Hook Form and Zod are the standard form libraries.

Forms must provide:

- Client-side validation.
- Accessible field labels.
- Field-level error messages.
- Submission loading states.
- Duplicate submission prevention.
- Backend validation error mapping.
- General error handling.

Backend validation remains authoritative.

Client-side validation is not a security boundary.

## 11. Pagination

Standard pagination defaults:

- Default page: 1.
- Default page size: 20.
- Maximum page size: 100.

Pagination metadata follows the backend API contract.

Use the shared DataPagination component.

Navigation must be disabled while necessary requests are
processing and when the requested page is unavailable.

## 12. Reusable UI Components

Use shared components for common interface behavior.

Implemented shared components include:

- LoadingState
- ErrorState
- EmptyState
- DataPagination
- LanguageSwitcher
- PageContainer
- PageHeader

Prefer existing shadcn/ui components before creating new
primitive components.

Avoid duplicate implementations of common UI behavior.

## 13. Design System

The application uses semantic CSS design tokens.

Primary light-mode design colors:

- Primary: #2563EB
- Success: #15803D
- Warning: #B45309
- Information: #0369A1

Destructive colors are inherited from the configured theme.

Use semantic tokens instead of hardcoded component colors.

Light and dark themes are supported by next-themes.

Color must not be the only method of communicating status.

The current theme is a development baseline and may be refined
during product UI design.

## 14. Typography

Geist is the primary Latin font.

Geist Mono is available for identifiers and technical content.

Noto Sans Sinhala supports Sinhala interface content.

Sinhala text must remain readable without clipping,
inappropriate letter spacing or restricted line heights.

Final typography must be visually tested using real Sinhala
questions, answers and examination feedback.

## 15. Responsive Layout

All application interfaces must support mobile, tablet and
desktop screen sizes.

Use PageContainer and PageHeader where appropriate.

Avoid unnecessary fixed-width layouts.

Tables and examination content must remain usable on smaller
screens.

Student submission workflows must prioritize mobile usability.

## 16. Localization

Supported languages:

- English: en
- Sinhala: si

The default language is English.

Translation dictionaries are maintained in:

    src/lib/i18n/messages/en.ts
    src/lib/i18n/messages/si.ts

Both dictionaries must contain matching translation keys.

Use the locale provider and translation function for shared
interface messages.

Language preferences are persisted locally.

Language changes must update the document language attribute.

Translation parameters use named placeholders.

Student answers, tutor questions and AI-generated feedback
must not be automatically translated or altered.

Backend-provided messages require separate localization
handling when appropriate.

## 17. Accessibility

Use semantic HTML and accessible UI primitives.

Provide:

- Keyboard-accessible controls.
- Visible focus indicators.
- Accessible form labels.
- Meaningful button names.
- Appropriate loading and error announcements.
- Reduced-motion support where applicable.
- Adequate color contrast.

The existing implementation is not a complete accessibility
certification.

## 18. Authentication and Tenant Security

Backend authentication (AIT-017) and the tenant foundation (AIT-016)
are integrated into the frontend by AIT-018. See:

    docs/frontend/authentication-authorization-integration.md

Tenant-scoped pages live under /t/[tenantSlug]/[workspace] and must
use the backend-validated tenant context (useActiveTenant), the
permission helpers and tenant-scoped query keys described there.

Frontend access checks improve user experience but must never
replace backend authorization.

Tenant identifiers supplied by the browser must not be
considered proof of authorization.

Private student information must not be exposed through
shared server caches or public static pages.

Do not cache private tenant data without explicit isolation
and authorization controls.

### 18b. Academic modules (AIT-021/022)

- Use `useTenantMutation` for every student, subject, class and enrollment
  mutation; invalidate only the affected tenant resources.
- Show temporary passwords only through `TemporaryPasswordPanel` in component
  state, with `gcTime: 0` on the mutation; never in URLs, storage or toasts.
- Hide administrator controls with `academics.administer`, never by role
  name; the backend scopes tutors to their assigned classes regardless.
- Generate CSV files only with `lib/csv.ts` (`toCsv`), which neutralizes
  spreadsheet formulas.
- Capture a confirmation dialog's action when it opens.

### 18c. Examinations, files and marking schemes (AIT-023..025)

- Marks are decimal strings; use `lib/marks.ts` (integer thousandths) for totals and comparisons, never `Number` arithmetic on marks.
- Private files are fetched with the session as Blobs (`fetchExamFile`); never build or display storage URLs and always revoke object URLs.
- Marking scheme saves must send the `lock_version` that was loaded and handle `STALE_SCHEME` without discarding the page.
- Mark AI-suggested content distinctly and never approve automatically.
- Only files with `usable: true` may be previewed or downloaded; show pending/rejected/not-scanned states and poll only while files are pending.
- Label output of the test provider (`is_test_provider`, scheme `ai_provider === "fake"`) as not real AI.
- Secrets (AI keys) are write-only: password inputs, cleared from component state on submit, mutation state reset when the request ends, never rendered (only the last four characters from the server), never placed in query caches or browser storage.

### 18d. Student portal and submissions (AIT-026/027)

- Student pages use `/my/*` endpoints only; staff pages must never render in the student workspace (check the workspace and permissions, the backend enforces it regardless).
- Answer files are uploaded through `useUploadAnswer` (tenant-bound, not cached) and fetched only as Blobs; never store answer papers or submission data in browser storage.
- Show the server's deadline, availability and grace (`schedule`), never the device clock, for submission decisions.
- Finalization must send the `lock_version` the student reviewed and show the page order in the confirmation; handle `STALE_SUBMISSION` with a reload action and treat `already_submitted` as success.
- Poll a draft only while files are pending; ordering controls must be keyboard accessible (buttons, not drag-only).

## 19. Environment Configuration

Public frontend configuration is validated using Zod.

Supported environment variables:

- NEXT_PUBLIC_APP_NAME
- NEXT_PUBLIC_APP_URL
- NEXT_PUBLIC_API_URL
- NEXT_PUBLIC_BACKEND_URL (optional; Laravel root for Sanctum,
  defaults to the origin of NEXT_PUBLIC_API_URL)

NEXT_PUBLIC variables are visible to the browser.

Never place the following in frontend environment variables:

- Gemini API keys.
- Database passwords.
- Laravel application keys.
- Payment gateway secrets.
- Private service credentials.

Local environment files must remain excluded from Git.

## 20. Logging and Privacy

Do not log:

- Student answers.
- Examination documents.
- Authentication credentials.
- Session tokens.
- Private API response payloads.
- Personal student information.

Use safe error messages and request identifiers for support.

Production monitoring must follow the project's privacy
and retention policies.

## 21. Testing Standards

Unit tests must cover shared utilities, validation,
API response handling and reusable components.

Component tests must verify user-visible behavior.

End-to-end tests must cover critical application workflows.

New business modules must include tests for:

- Successful operations.
- Invalid input.
- Authorization failures.
- Empty states.
- Network and server errors.
- Relevant tenant boundaries.

Backend tenant isolation must be verified independently.

## 22. Development Commands

Run the following from the frontend directory:

    npm ci
    npm run dev
    npm run typecheck
    npm run lint
    npm run format
    npm run format:check
    npm run test
    npm run test:coverage
    npm run build
    npm run test:e2e
    npm audit

## 23. AIT-014 Validation Results

Validation performed on 2026-12-14:

- TypeScript: passed.
- ESLint: passed.
- Prettier: passed.
- Unit test files: 11 passed.
- Unit tests: 56 passed.
- Playwright E2E tests: 1 passed.
- Production build: passed.
- npm audit: zero reported vulnerabilities.

Reported V8 coverage:

- Statements: 94.73%.
- Branches: 94.23%.
- Functions: 89.74%.
- Lines: 94.69%.

Coverage percentages apply to the files included in the
current coverage report.

They do not represent coverage of the complete application.

Live connectivity to the Laravel v1 health endpoint was
verified during development.

The temporary development health page was removed.

## 24. Known Limitations

- Authentication and tenant access were implemented in AIT-018;
  see the integration document for their limitations.
- Business module interfaces are not yet implemented.
- Full browser-based language switching tests are pending.
- Live API disconnection and recovery testing is unconfirmed.
- Complete accessibility and responsive visual audits are
  pending.
- ESLint 9 is a temporary compatibility baseline and requires
  a future supported-version upgrade.
- Production hosting compatibility requires verification.
- Build-time font availability must be considered in CI.
- Coverage configuration may be expanded as modules grow.

## 25. Definition of Done

Future frontend changes must:

- Follow the architecture and naming conventions.
- Use shared API and validation infrastructure.
- Include appropriate automated tests.
- Pass TypeScript, ESLint and formatting checks.
- Pass production compilation.
- Avoid exposing sensitive information.
- Respect tenant isolation requirements.
- Include relevant documentation.
- Be reviewed before merging into develop.

## 26. Conclusion

AIT-014 establishes the frontend development foundation
required for subsequent AI Tuition Platform modules.

The standards support the Phase 1 single-tutor application
and provide a foundation for the Phase 2 multi-tenant SaaS.

This task does not represent a production-ready application.
