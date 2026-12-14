# AI Tuition Platform - Backend Development Standards

Document ID: AIT-DOC-006
Version: 1.0
Task: AIT-013
Date: 2026-12-14

## 1. Purpose

Define consistent backend development conventions for
the single-tutor MVP and future multi-tenant SaaS platform.

## 2. Technology Baseline

- PHP 8.5.12 local development
- Laravel 13.46.0
- MySQL 8.4
- Composer
- PHPUnit
- Laravel Pint
- REST API
- OpenAPI 3.1

## 3. Application Architecture

Use a modular monolith.

Business logic belongs in module services or actions.
Controllers coordinate requests and responses.
Avoid unnecessary cross-module dependencies.

## 4. Module Structure

- Tenant
- Auth
- User
- Tutor
- Student
- Classroom
- Examination
- Submission
- AI
- Result
- Reporting

Create internal directories when required.

## 5. API Versioning

All business endpoints must use /api/v1.

Register versioned routes through routes/api.php
and routes/api/v1/routes.php.

Breaking contract changes require a new API version
or an explicitly coordinated migration.

## 6. Standard API Responses

Use App\Support\Api\ApiResponse.

JSON responses contain:

- success
- message
- data
- meta
- errors
- request_id

Use API Resources to serialize business entities.
Never return unrestricted model attributes.

Binary downloads, streaming responses, CORS preflight
responses and empty HTTP responses are exceptions to
the JSON envelope requirement.

## 7. HTTP Status Codes

- 200: Successful request
- 201: Resource created
- 202: Asynchronous operation accepted
- 400: Invalid request
- 401: Authentication required
- 403: Access denied
- 404: Resource not found
- 405: Method not allowed
- 409: Resource conflict
- 413: Payload too large
- 415: Unsupported media type
- 419: Session or CSRF error
- 422: Validation failed
- 429: Rate limit exceeded
- 500: Unexpected internal error
- 502: Upstream service error
- 503: Service unavailable
- 504: Upstream timeout

## 8. Exception Handling

Use ApiException for controlled business exceptions.

Use stable uppercase error codes.
Only public-safe messages may be exposed.

Unexpected internal errors must return generic messages.
Never expose stack traces, SQL statements, credentials,
provider responses or private storage paths.

Preserve applicable Retry-After, Allow,
WWW-Authenticate and rate limit headers.

## 9. Request Correlation

Generate server-side ULIDs for request correlation.

Return the same identifier in the X-Request-ID header
and JSON response body.

Do not trust arbitrary client-provided request IDs.

## 10. Request Validation

Use Laravel Form Requests for business operations.

ApiFormRequest denies authorization by default.
Concrete request classes must explicitly authorize access.

Validate types, lengths, formats, ranges and allowed values.
Use validated data rather than unrestricted request input.

## 11. Pagination

Default page: 1.
Default page size: 20.
Maximum page size: 100.

Use Pagination rules and ApiResponse::paginated.

Authorize and scope database queries before pagination.
Serialize results using API Resources.

## 12. Filtering and Sorting

Allowlist supported filter and sort parameters.

Reject invalid filter values.
Never interpolate untrusted SQL identifiers or expressions.

Use deterministic ordering with a unique tie-breaker.
Apply tenant restrictions before filters and pagination.

These conventions must be implemented in each relevant module.

## 13. Rate Limiting

Initial configurable limits:

- Authenticated API: 120 requests/minute per user.
- Guest API: 60 requests/minute per IP.
- Health API: 60 requests/minute per IP.

Health throttling is implemented.

General API throttling must be attached to future routes.
Authentication, uploads and AI operations require
dedicated limits.

Use a shared rate limiter cache in production.
Review trusted proxy configuration and shared-IP behavior.

## 14. Authentication and Authorization

Use first-party Laravel Sanctum cookie authentication.

Implement secure sessions and CSRF protection.
Validate active tenant membership and permissions.

Authentication is scheduled for AIT-017.
Tenant isolation is scheduled for AIT-016.

Never trust frontend-provided tenant identifiers
without server-side authorization.

## 15. Database Standards

Follow the approved database architecture.

Use transactions for related state changes.
Use tenant-scoped queries and appropriate constraints.

Never run destructive tests against development
or production databases.

Preserve the existing isolated testing database guard.

## 16. Idempotency

Require idempotency protection for operations that may
create duplicate submissions, AI jobs or financial records.

Scope idempotency keys by tenant, actor and operation.
Store a request fingerprint and operation result.

Reject key reuse with a different request payload.

Use atomic database constraints and transactions.

Implementation is deferred to the relevant business modules.

## 17. Asynchronous Processing

Use HTTP 202 for accepted background operations.

Return a resource identifier and status endpoint.

Persist job state before dispatch.
Dispatch after database commit.
Use bounded retries and restore tenant context.

Never include secrets or raw documents in queue payloads.

## 18. Structured Logging

Log request ID, HTTP method, route name,
response status and execution duration.

Do not log raw student answers, passwords,
cookies, tokens, API keys or document contents.

Comprehensive exception and third-party log redaction
must be verified before production.

## 19. Security Standards

Use least privilege and server-side authorization.

Keep private files outside the public web root.
Encrypt sensitive integration credentials.

Use explicit trusted CORS origins when implementing
credentialed frontend authentication.

Disable production debug output and PHP version exposure.

Never commit environment files or private samples.

## 20. AI Processing Standards

Use the Gemini provider abstraction.

Persist AI evaluation and verification results.
Validate output schemas and marking constraints.

Do not publish incomplete or unverified marks.
Preserve original evaluations and correction history.

Enforce tenant-specific usage and budget limits.

## 21. Testing Standards

Every business feature requires automated tests.

Cover successful requests, validation, authorization,
error handling and tenant isolation.

Mock external AI requests in automated CI tests.

Use Laravel Pint for PHP formatting.

## 22. OpenAPI Documentation

Maintain docs/api/openapi.yaml.

Update the specification whenever API contracts change.

Document request parameters, response schemas,
authorization requirements and error responses.

## 23. Health Endpoint

GET /api/v1/health

Provides API liveness, service name,
API version and UTC timestamp.

The endpoint does not verify database,
queue or Gemini service readiness.

## 24. Implementation Validation

AIT-013 initial implementation results:

- 29 automated tests passed.
- 107 assertions passed.
- 45 PHP files passed Laravel Pint.
- Composer platform requirements passed.
- No security advisories reported by Composer audit.
- Route caching passed.
- Existing database isolation tests passed.

## 25. Deferred Production Requirements

- Sanctum authentication and authorization.
- Multi-tenant isolation.
- Credentialed CORS configuration.
- Comprehensive sensitive log redaction.
- Production Redis rate limiting.
- Dedicated login and upload throttling.
- Persistent idempotency enforcement.
- Database and queue readiness monitoring.
- Production deployment security verification.

These requirements are not completed by AIT-013.

## Authentication and Authorization — AIT-017

The platform uses Laravel Sanctum first-party
session-based authentication.

Protected frontend APIs require:

- A trusted stateful frontend origin.
- A valid authenticated browser session.
- An active user account.
- CSRF protection for state-changing requests.
- Active tenant membership for tenant-scoped endpoints.
- Explicit permissions for protected business operations.

Bearer tokens are not accepted by the first-party
authentication endpoints.

Authentication and authorization must be enforced
by the backend independently of frontend route guards.

The authorization catalog must be initialized before
tenant provisioning:

php artisan db:seed --class=AuthorizationSeeder

HTTP 419 responses use the SESSION_EXPIRED error code.

Authentication architecture:

../architecture/authentication-authorization.md

API contracts:

openapi.yaml
