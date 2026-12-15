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
