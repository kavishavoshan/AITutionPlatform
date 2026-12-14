# Multi-tenant Foundation

Document ID: AIT-DOC-014
Version: 1.0
Date: 2026-12-14
Task: AIT-016
Project: AI Tuition Platform
Status: Local implementation validated

## 1. Purpose

The multi-tenant foundation supports the initial single-tutor
deployment and future commercial multi-tutor SaaS expansion.

The application uses a shared MySQL database with explicit
tenant ownership and application-level tenant isolation.

## 2. Architecture

- Laravel modular monolith.
- Shared MySQL database.
- Global user identities.
- Tenant-specific memberships.
- Tenant-specific settings.
- Numeric internal primary keys.
- Public ULID identifiers.
- Backend-controlled tenant resolution.
- No external tenancy package.

## 3. Database Tables

### tenants

Stores tuition business identities.

Supported statuses:

- active
- suspended
- closed

### tenant_settings

Stores tenant-specific configuration.

Each tenant has at most one settings record.

### tenant_memberships

Connects global users to individual tenants.

Supported statuses:

- active
- disabled

A user can belong to multiple tenants.

A user cannot have duplicate memberships within one tenant.

## 4. Database Constraints

The implementation includes:

- Unique tenant slugs.
- Unique public ULIDs.
- Unique tenant settings.
- Unique tenant and user membership combinations.
- Foreign key constraints.
- Restricted parent record deletion.
- Canonical case-sensitive enum CHECK constraints.
- Composite tenant and record identifiers.

## 5. Models

Implemented models:

- App\Models\Tenant
- App\Models\TenantSetting
- App\Models\TenantMembership
- App\Models\User

User identities remain global.

Tenant-specific authorization is handled through memberships
and future role assignments.

## 6. Tenant Context

Class:

App\Modules\Tenant\Services\TenantContext

The context is registered as a scoped container service.

It stores the resolved tenant and membership.

The resolved internal tenant ID, public ID and slug are
captured independently of mutable Eloquent model attributes.

Context initialization rejects invalid tenant and membership
combinations.

An initialized context cannot be overwritten.

Missing context causes protected operations to fail.

The underlying Eloquent objects are not immutable.

## 7. Tenant Resolver

Class:

App\Modules\Tenant\Services\TenantResolver

The resolver validates:

- Existing active user.
- Existing active tenant.
- Active membership.
- Matching user and tenant.
- Membership is not disabled.

The resolver operates before tenant context initialization.

## 8. Tenant Query Scope

Class:

App\Modules\Tenant\Scopes\TenantScope

The scope automatically adds the resolved tenant ID
condition to supported Eloquent queries.

Queries without an established tenant context fail closed.

## 9. Tenant Ownership Trait

Trait:

App\Modules\Tenant\Concerns\BelongsToTenant

Future tenant-owned business models should use this trait
where appropriate.

The trait:

- Registers the tenant global scope.
- Assigns tenant ownership during creation.
- Rejects conflicting tenant ownership.
- Rejects tenant ownership changes on model saves.
- Rejects cross-tenant model updates and deletions.

The trait is not applied to global identities or models
required for pre-context tenant resolution.

## 10. HTTP Middleware

Class:

App\Modules\Tenant\Middleware\ResolveTenantMiddleware

Middleware alias:

tenant

Proposed tenant API route pattern:

/api/v1/tenants/{tenantSlug}/...

Expected execution order:

1. Request identification.
2. Authentication.
3. Tenant resolution.
4. Route model binding.
5. Authorization.
6. Business operation.
7. Tenant context cleanup.

Tenant resolution is configured to precede SubstituteBindings.

Full authenticated route binding integration must be
validated during AIT-017.

## 11. HTTP Error Handling

Unauthenticated requests return HTTP 401.

Unknown and inaccessible tenants return HTTP 404.

Suspended tenants, closed tenants and disabled memberships
are rejected.

Tenant context is cleared after request completion,
including exception paths.

## 12. Tenant Provisioning

Class:

App\Modules\Tenant\Services\TenantProvisioningService

Provisioning creates:

- Tenant.
- Tenant settings.
- Initial active membership.

All three operations execute within a database transaction.

An active existing user is required.

Duplicate slugs and invalid slug formats are rejected.

Role assignment is not included in AIT-016.

## 13. Default Tenant Configuration

- Status: active
- Timezone: Asia/Colombo
- Locale: en
- Publication mode: manual
- Publication enabled: false
- Maximum upload size: 10 MB
- Maximum pages: 10
- Allowed formats: PDF, JPEG, PNG, WebP
- Retention policy: not configured

These settings are provisional MVP defaults.

Upload restrictions will be enforced by the submission
module when implemented.

Automatic publication remains disabled until the AI
verification workflow is validated.

## 14. Factories and Seeders

TenantFactory supports:

- Active tenants.
- Suspended tenants.
- Closed tenants.

DevelopmentTenantSeeder creates two synthetic tuition
businesses for local development.

The seeder checks the environment and database identity.

The seeder has not been executed against the development
database during AIT-016.

No real client tenant has been provisioned.

## 15. Automated Testing

Backend baseline before AIT-016: 48 tests.

AIT-016 introduces 80 additional tests.

Final local validation:

- 128 passing tests.
- 268 assertions.
- Zero failed tests.
- 76 PHP files passing Pint.
- Route caching successful.
- Composer platform requirements passed.
- No Composer security advisories reported.

Test groups:

- TenantDatabaseMigrationTest: 4 tests.
- TenantModelTest: 8 tests.
- TenantContextTest: 13 tests.
- TenantScopeTest: 14 tests.
- TenantProvisioningTest: 7 tests.
- TenantMiddlewareTest: 14 tests.
- TenantFactoryTest: 5 tests.
- TenantDatabaseConstraintTest: 11 tests.
- TenantHardeningTest: 4 tests.

Tests use the isolated ai_tuition_test database.

## 16. Security Development Rules

Never trust tenant IDs supplied by clients.

Always resolve tenant membership on the backend.

Never use unrestricted tenant-owned queries in controllers.

Raw SQL and query builder operations require explicit
tenant conditions and security review.

Bulk updates must not modify tenant ownership.

Insert, upsert, quiet model operations and explicit scope
removal can bypass model event protections.

Do not retain tenant-scoped builders or model instances
across unrelated tenant operations.

Do not expose internal numeric IDs through public APIs.

Tenant membership is not a substitute for role-based
authorization.

## 17. Known Limitations and Follow-up Work

AIT-017:

- Authentication.
- Role and permission migrations.
- Tenant owner role assignment.
- Protected API routes.
- Global user status enforcement.
- Authentication and middleware ordering integration tests.

Before business module implementation:

- Safe bulk write operations.
- Tenant-owned foreign key integrity.
- Tenant-specific authorization policies.

Before AI processing:

- Queue worker tenant context initialization.
- Queue worker context cleanup.
- Tenant-specific AI credentials.
- Tenant-specific storage isolation.

Before public SaaS onboarding:

- Concurrent duplicate registration handling.
- Public registration security.
- Subscription and usage controls.

Infrastructure:

- GitHub branch protection remains deferred from AIT-015.
- Previously exposed database credentials require rotation
  if still active or reused.

## 18. Implementation Boundaries

AIT-016 does not introduce:

- Public tenant registration.
- Production authentication endpoints.
- Subscription management.
- Payment integration.
- Student management.
- Examination management.
- Production AI processing.

No new external package is required.

## 19. Completion Criteria

- Local implementation complete.
- Database migrations applied.
- Automated tests passing.
- Code formatting validated.
- Technical documentation created.
- GitHub CI validation pending.
- Pull request merge pending.


## Authentication Integration — AIT-017

The multi-tenant foundation is integrated with the
authentication and authorization module.

Tenant provisioning now assigns the tenant_owner role
to the initial active membership within the provisioning
transaction.

The authorization catalog must exist before provisioning.

Authenticated users may retrieve their active tenant
memberships through the authentication API.

Tenant context is resolved using the requested slug,
authenticated user and active membership.

Platform roles do not automatically grant tenant access.

Tenant permissions are evaluated against the current
authorized membership.

Resource-level authorization and student ownership
checks remain mandatory for future business modules.

See authentication-authorization.md for authentication
flows, role definitions, API integration and security
requirements.
