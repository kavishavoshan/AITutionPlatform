import { API_ERROR_CODES } from "@/constants/api-errors";
import { ApiError } from "@/lib/api/api-error";
import type { LocalizedMessage } from "@/lib/auth/error-messages";
import type { TranslationKey } from "@/lib/i18n/messages/en";

const CODE_MESSAGES: Record<string, TranslationKey> = {
  ACCOUNT_EXISTS: "tenantAdmin.errors.accountExists",
  MEMBER_EXISTS: "tenantAdmin.errors.memberExists",
  LAST_OWNER: "tenantAdmin.errors.lastOwner",
  SELF_DEMOTION_NOT_ALLOWED: "tenantAdmin.errors.selfDemotion",
  SELF_DISABLE_NOT_ALLOWED: "tenantAdmin.errors.selfDisable",
  LAST_ROLE: "tenantAdmin.errors.lastRole",
  MEMBERSHIP_INACTIVE: "tenantAdmin.errors.membershipInactive",
  ROLE_NOT_ASSIGNABLE: "tenantAdmin.errors.roleNotAssignable",
  PROFILE_NOT_APPLICABLE: "tenantAdmin.errors.profileNotApplicable",
  STUDENT_MEMBERSHIP: "tenantAdmin.errors.studentMembership",
  // AIT-021 / AIT-022
  STUDENT_CODE_TAKEN: "academics.errors.studentCodeTaken",
  ACCOUNT_UNAVAILABLE: "academics.errors.accountUnavailable",
  EMAIL_CHECK_LIMIT: "academics.errors.emailCheckLimit",
  IDEMPOTENCY_KEY_REUSED: "academics.import.errors.keyReused",
  REGISTRATION_CONFLICT: "academics.errors.registrationConflict",
  STUDENT_INACTIVE: "academics.errors.studentInactive",
  ACCOUNT_NOT_EXCLUSIVE: "academics.errors.accountNotExclusive",
  SUBJECT_CODE_TAKEN: "academics.errors.subjectCodeTaken",
  SUBJECT_INACTIVE: "academics.errors.subjectInactive",
  CLASS_CODE_TAKEN: "academics.errors.classCodeTaken",
  CLASS_INACTIVE: "academics.errors.classInactive",
  TUTOR_NOT_ELIGIBLE: "academics.errors.tutorNotEligible",
  STUDENTS_NOT_ELIGIBLE: "academics.errors.studentsNotEligible",
  ENROLLMENT_CONFLICT: "academics.errors.enrollmentConflict",
  NOT_ENROLLED: "academics.errors.notEnrolled",
  IMPORT_INVALID: "academics.import.errors.invalid",
  IMPORT_CONFLICT: "academics.import.errors.conflict",
  IMPORT_HEADERS_INVALID: "academics.import.errors.headers",
  IMPORT_EMPTY: "academics.import.errors.empty",
  IMPORT_TOO_MANY_ROWS: "academics.import.errors.tooManyRows",
  IMPORT_FILE_TOO_LARGE: "academics.import.errors.tooLarge",
  IMPORT_FILE_ENCODING: "academics.import.errors.encoding",
};

/** Maps tenant administration API errors to localized messages. */
export function getTenantAdminErrorMessage(error: unknown): LocalizedMessage {
  if (!(error instanceof ApiError)) {
    return { key: "auth.errors.unexpected" };
  }

  const mapped = CODE_MESSAGES[error.code];

  if (mapped) {
    return { key: mapped };
  }

  if (
    error.code === API_ERROR_CODES.NETWORK_ERROR ||
    error.code === API_ERROR_CODES.REQUEST_TIMEOUT
  ) {
    return { key: "auth.errors.network" };
  }

  switch (error.status) {
    case 403:
      return { key: "tenantAdmin.errors.forbidden" };
    case 404:
      return { key: "tenantAdmin.errors.notFound" };
    case 422:
      return { key: "tenantAdmin.errors.validation", requestId: error.requestId };
    case 429:
      return { key: "auth.errors.rateLimited" };
    default:
      return { key: "auth.errors.server", requestId: error.requestId };
  }
}

/** Field names the server rejected (422), for highlighting form fields. */
export function getRejectedFields(error: unknown): string[] {
  return error instanceof ApiError && error.isValidationError && error.fields
    ? Object.keys(error.fields)
    : [];
}
