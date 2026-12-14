# Frontend Initialization

## Document Information

- Project: AI Tuition Platform
- Task: AIT-012
- Version: 1.0
- Date: 2026-12-14
- Status: Implementation complete, pending merge

## 1. Purpose

Establish the frontend application foundation for the AI Tuition
Platform, supporting the single-tutor MVP and future multi-tenant
SaaS expansion.

## 2. Technology Stack

| Technology | Version |
|---|---|
| Node.js | 26.15.0 LTS |
| npm | 11.21.3 |
| Next.js | 16.5.1 |
| React | 19.3.1 |
| TypeScript | 5.9.3 |
| Tailwind CSS | 4.3.3 |
| shadcn/ui | 4.24.1 |
| Base UI | 1.9.0 |
| TanStack Query | 5.108.7 |
| Axios | 1.22.0 |
| React Hook Form | 7.93.0 |
| Zod | 4.6.7 |
| Lucide React | 1.91.0 |
| Next Themes | 0.4.6 |
| ESLint | 9.39.5 |
| Prettier | 3.10.3 |
| Vitest | 5.1.2 |
| Playwright | 1.66.0 |

## 3. Application Architecture

The frontend uses the Next.js App Router with TypeScript,
React Server Components and client components where required.

The application is structured to support:

- Authentication pages
- Tutor portal
- Student portal
- Platform administration portal
- Shared components
- Feature-based modules
- Centralized API services
- Application providers
- Environment configuration
- Automated testing

## 4. Directory Structure

    frontend/
      public/
      src/
        app/
          (auth)/
          tutor/
          student/
          platform-admin/
        components/
          ui/
          common/
          layouts/
          forms/
        config/
        constants/
        features/
        hooks/
        lib/
        providers/
        services/
        types/
      tests/
        unit/
        e2e/

## 5. Environment Configuration

The committed .env.example provides the public environment template.

Local developers create .env.local from this template.

Environment variables:

- NEXT_PUBLIC_APP_NAME
- NEXT_PUBLIC_APP_URL
- NEXT_PUBLIC_API_URL

Environment values are validated using Zod.

Local frontend URL: http://localhost:3000

Proposed backend API URL: http://localhost:8000/api/v1

Public frontend environment variables must never contain secrets.

## 6. Application Configuration

Default application settings:

- Application name: AI Tuition Platform
- Default locale: English
- Supported locale targets: English and Sinhala
- Timezone: Asia/Colombo
- Currency: LKR

Localization and Sinhala typography will be implemented separately.

## 7. API Client

A centralized Axios client is available at:

    src/lib/api-client.ts

Configuration:

- Environment-based API base URL
- Request timeout: 30000 milliseconds
- JSON response Accept header

Authentication, CSRF protection, tenant authorization and
standardized API error handling are deferred.

## 8. State Management

TanStack Query is configured for server-state management.

Default settings:

- Stale time: 30 seconds
- Garbage collection time: 5 minutes
- Automatic query retries disabled
- Automatic mutation retries disabled
- Window-focus refetching disabled

Private query data must be scoped and cleared appropriately
during authentication and tenant changes.

## 9. Application Providers

The root layout integrates:

- Theme provider
- TanStack Query provider
- Tooltip provider
- Sonner notification component

The theme provider supports light, dark and system themes.

## 10. UI Foundation

The selected shadcn/ui configuration uses:

- Base UI component library
- Base Nova preset
- Neutral base color
- CSS variables
- Lucide icons

Twenty initial reusable UI components are installed.

The current homepage is a temporary initialization screen.

## 11. Code Quality

ESLint uses Next.js core web vitals and TypeScript configurations.

Prettier is configured with:

- Two-space indentation
- Double quotes
- Semicolons
- Trailing commas
- Maximum preferred line width of 100 characters
- Tailwind CSS class sorting

TypeScript strict mode is enabled.

## 12. Automated Testing

Vitest provides unit and component testing.

React Testing Library and jsdom support component tests.

Playwright provides browser-based end-to-end testing.

The E2E development server uses port 3100 to avoid conflicts
with the normal development server.

Initial test coverage:

- Class name combination
- Conditional class names
- Conflicting Tailwind classes
- Button rendering
- Button disabled state
- Application homepage browser smoke test

## 13. Validation Results

- Prettier: Passed
- TypeScript: Passed
- ESLint: Passed
- Unit test files: 2 passed
- Unit tests: 5 passed
- Coverage report: Generated
- Playwright tests: 1 passed
- Production build: Passed
- npm audit: 0 reported vulnerabilities
- Dependency tree: No invalid dependencies detected

The coverage result is not representative of the entire
application because most business modules are not implemented.

## 14. Development Commands

    npm ci
    npm run dev
    npm run build
    npm run start
    npm run typecheck
    npm run lint
    npm run format
    npm run format:check
    npm test
    npm run test:watch
    npm run test:coverage
    npm run test:e2e
    npm audit

Create .env.local from .env.example before running the application.

Install Playwright Chromium when preparing a new environment.

## 15. Security Requirements

- Never expose Gemini API credentials in frontend code.
- Never expose database credentials in frontend code.
- Never trust frontend tenant identifiers for authorization.
- Avoid persistent storage of sensitive authentication tokens.
- Clear private cached data when changing tenant or identity.
- Do not share private server caches across tenants.
- Exclude local environment files and generated artifacts from Git.

## 16. Known Limitations and Technical Debt

ESLint 9.39.5 is temporarily retained because the current
Next.js ESLint plugins declare incompatible peer dependencies
with ESLint 10. Upgrade when compatible supported versions
are available.

Cache Components and Partial Prefetching remain enabled.
Authenticated and tenant-specific data caching must be
reviewed before implementing private application routes.

Production Node.js hosting compatibility requires validation.

The current frontend does not implement authentication,
tenant resolution, business modules or live Laravel API
integration.

Update (AIT-018): authentication, tenant context management and
frontend route protection are now implemented. See
docs/frontend/authentication-authorization-integration.md.

## 17. Deferred Implementation

- Backend API response integration
- Authentication and authorization
- Tenant context management
- Frontend route protection
- Final branding and typography
- Sinhala localization
- Tutor dashboard
- Student dashboard
- Examination management
- Paper submission
- AI marking results
- CI/CD quality gates

## 18. Completion Summary

AIT-012 establishes the frontend application foundation,
development tooling, shared providers, API client,
environment configuration and automated testing infrastructure.

The frontend is ready for subsequent development standards
and application module implementation, subject to final
repository review and merge.
