# Backend Initialization

Task: AIT-011
Project: AI Tuition Platform
Version: 1.0
Date: 2026-12-14

## 1. Technology Stack

- PHP 8.5.12
- Laravel Framework 13.46.0
- Composer 2.11.4
- MySQL Server 8.4.13
- PHPUnit
- Laravel Pint

## 2. Backend Architecture

The Laravel backend is the foundation for the
multi-tenant AI Tuition Platform.

Business modules will be implemented incrementally
according to the system and database architecture.

## 3. Environment Configuration

Development database:
- Database: ai_tuition_dev
- Username: ai_tuition_dev_user
- Host: 127.0.0.1
- Port: 3307

Testing database:
- Database: ai_tuition_test
- Username: ai_tuition_test_user
- Host: 127.0.0.1
- Port: 3307

Development and testing use separate credentials
and application encryption keys.

Actual credentials must never be committed.

## 4. Environment Templates

- .env.example
- .env.testing.example

Configure local environment files from the
corresponding templates and generate separate
application keys.

## 5. Initial Database Tables

- users
- password_reset_tokens
- sessions
- cache
- cache_locks
- jobs
- job_batches
- failed_jobs
- migrations

The users table follows AIT-010 identity requirements.

Users have numeric internal primary keys and unique
public ULIDs. Tenant relationships will be implemented
through tenant memberships.

## 6. Testing Safety

Automated Laravel application tests verify:

- Application environment is testing.
- Database connection is MySQL.
- Database name is ai_tuition_test.
- Database username is ai_tuition_test_user.
- Actual connected database identity is correct.

The testing database account cannot access the
development database.

The safety guard currently targets the local
environment. CI compatibility will be addressed
during AIT-015.

## 7. Validation Results

- Initial testing migrations: Passed
- Migration rollback: Passed
- Migration recovery: Passed
- Database integration tests: Passed
- Automated tests: 7 passed
- Assertions: 19 passed
- Laravel Pint: 27 files passed

## 8. Local Development Commands

Install dependencies:
    composer install

Generate development application key:
    php artisan key:generate

Generate testing application key:
    php artisan key:generate --env=testing

Run migrations:
    php artisan migrate

Start development server:
    php artisan serve

Run automated tests:
    php artisan test

Check coding standards:
    ./vendor/bin/pint --test

Check dependency security:
    composer audit

## 9. Security Requirements

- Never commit environment credentials.
- Never commit application encryption keys.
- Never execute destructive migrations on production.
- Verify database identity before migrations.
- Maintain separate development and testing databases.
- Store passwords as secure hashes.

## 10. Deferred Implementation

- API response standards
- API versioning
- Tenant foundation
- Authentication and authorization
- Email normalization
- User status enforcement
- Roles and permissions
- Business modules
- Redis and Horizon
- CI/CD integration

These requirements will be implemented through
their respective development tasks.
