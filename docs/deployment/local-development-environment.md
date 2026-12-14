# AI Tuition Platform - Local Development Environment

## Document Information

- Document ID: AIT-DOC-013
- Version: 1.0
- Task: AIT-002
- Date: 2026-12-14
- Status: Initial baseline

## 1. Development Tools

| Technology | Version |
|---|---|
| Operating System | Windows |
| Terminal | Git Bash |
| Git | 2.47.1 |
| PHP | 8.5.12 |
| Composer | 2.11.4 |
| Node.js | 22.13.1 |
| npm | 10.9.2 |
| MySQL | 8.4.13 |
| Python | 3.13.1 |

## 2. Required PHP Extensions

- pdo_mysql
- pdo_sqlite
- sqlite3
- curl
- openssl
- mbstring
- intl
- gd
- fileinfo
- zip
- dom
- bcmath
- tokenizer
- xml

## 3. Database Configuration

- Host: 127.0.0.1
- Port: 3307
- Character set: utf8mb4
- Collation: utf8mb4_unicode_ci

### Development Database

- Database: ai_tuition_dev
- Username: ai_tuition_dev_user

### Testing Database

- Database: ai_tuition_test
- Username: ai_tuition_test_user

Database passwords must be stored securely
and never committed to version control.

## 4. Database Isolation

Development and testing use separate databases
and dedicated database users.

Each database user has privileges only on
its assigned database.

Automated tests must never use the development
or production database.

## 5. Queue Configuration

### Local Development

- Laravel database queue driver

### Staging and Production

- Redis queue driver
- Dedicated queue workers
- Laravel Horizon

Redis installation is deferred until required.

## 6. Environment Variables

Application credentials must be stored in
local environment files.

Environment example files must contain
placeholder values only.

Never commit:

- Database passwords
- Gemini API keys
- Application encryption keys
- Production credentials
- Student examination papers
- Student personal information
- Private AI research outputs

## 7. Security Requirements

- Use repository-specific Git identity.
- Maintain a private GitHub repository.
- Use dedicated database users.
- Maintain separate development and test databases.
- Keep dependencies updated.
- Never use MySQL root in application configuration.
- Do not expose database services publicly.
- Use anonymized or synthetic student data for testing.

## 8. Verification Results

- PHP extension verification: PASSED
- Composer diagnostic checks: PASSED
- Composer vulnerability check: PASSED
- MySQL service verification: PASSED
- Development database connection: PASSED
- Testing database connection: PASSED
- Test-to-development database isolation: PASSED
- Git ignore verification: PASSED
- Git identity configuration: PASSED
- Database password rotation: COMPLETED
- Post-rotation connectivity: PENDING VERIFICATION
- GitHub branch protection: PENDING VERIFICATION

## 9. Deferred Configuration

- Laravel initialization
- Next.js initialization
- Redis installation
- Docker configuration
- WSL configuration
- Gemini API integration
- CI/CD pipeline configuration

## 10. Architecture Direction

Phase 1 supports a single tutor in production.

The system will maintain a multi-tenant-ready
architecture for future commercial SaaS expansion.

Phase 2 will introduce public tutor registration,
tenant onboarding, subscriptions and payment
gateway integration.
