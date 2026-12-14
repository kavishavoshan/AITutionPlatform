# Backend Business Modules

The application follows a modular monolith architecture.

## Module Responsibilities

| Module | Responsibility |
|---|---|
| Tenant | Tenant lifecycle, settings and membership |
| Auth | Authentication and session management |
| User | User identity and profile management |
| Tutor | Tutor-specific operations |
| Student | Student records and enrollment |
| Classroom | Subjects, classes and class membership |
| Examination | Examinations, questions and marking rubrics |
| Submission | Student paper uploads and processing |
| AI | Recognition, marking, verification and correction |
| Result | Marks, result revisions and publication |
| Reporting | PDF, Excel and analytical reports |

## Development Rules

- Controllers must remain thin.
- Business logic belongs in module services or actions.
- Validate incoming data using Form Requests.
- Use API Resources for response serialization.
- Enforce tenant authorization on every private resource.
- Use transactions for related database changes.
- Dispatch asynchronous work after successful commits.
- Never expose provider credentials or private storage paths.
- Never publish unverified or incomplete AI results.
- Add automated tests for business rules and authorization.
- Avoid unnecessary abstractions and cross-module dependencies.

Create internal module directories only when required.
