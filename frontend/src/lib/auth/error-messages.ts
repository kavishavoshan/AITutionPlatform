import { API_ERROR_CODES } from "@/constants/api-errors";
import { ApiError } from "@/lib/api/api-error";
import type { TranslationKey } from "@/lib/i18n/messages/en";
import type { TranslationParams } from "@/lib/i18n/translate";

export interface LocalizedMessage {
  key: TranslationKey;
  params?: TranslationParams;
  requestId?: string | null;
}

function isConnectivityError(error: ApiError): boolean {
  return (
    error.code === API_ERROR_CODES.NETWORK_ERROR || error.code === API_ERROR_CODES.REQUEST_TIMEOUT
  );
}

/**
 * Maps login failures to localized messages. Backend validation messages are
 * English-only, so they are not displayed directly.
 */
export function getLoginErrorMessage(error: unknown): LocalizedMessage {
  if (!(error instanceof ApiError)) {
    return { key: "auth.errors.unexpected" };
  }

  if (isConnectivityError(error)) {
    return { key: "auth.errors.network" };
  }

  if (error.code === API_ERROR_CODES.ALREADY_AUTHENTICATED) {
    return { key: "auth.login.errors.alreadyAuthenticated" };
  }

  switch (error.status) {
    case 422:
      return { key: "auth.login.errors.invalidCredentials" };
    case 419:
      return { key: "auth.login.errors.csrfExpired" };
    case 429:
      return error.retryAfter !== null && error.retryAfter > 0
        ? { key: "auth.errors.rateLimitedWithRetry", params: { seconds: error.retryAfter } }
        : { key: "auth.errors.rateLimited" };
    case 401:
    case 403:
      return { key: "auth.login.errors.unavailable", requestId: error.requestId };
    default:
      return { key: "auth.errors.server", requestId: error.requestId };
  }
}

/** Maps logout failures to honest, localized messages. */
export function getLogoutErrorMessage(error: unknown): LocalizedMessage {
  if (error instanceof ApiError) {
    if (isConnectivityError(error)) {
      return { key: "auth.logout.errors.network" };
    }

    if (error.status === 419) {
      return { key: "auth.logout.errors.csrfExpired" };
    }

    if (error.status === 429) {
      return { key: "auth.errors.rateLimited" };
    }

    return { key: "auth.logout.errors.failed", requestId: error.requestId };
  }

  return { key: "auth.logout.errors.failed" };
}

/** Generic message for failures while loading authentication data. */
export function getLoadErrorMessage(error: unknown): LocalizedMessage {
  if (error instanceof ApiError) {
    if (isConnectivityError(error)) {
      return { key: "auth.errors.network" };
    }

    if (error.status === 429) {
      return error.retryAfter !== null && error.retryAfter > 0
        ? { key: "auth.errors.rateLimitedWithRetry", params: { seconds: error.retryAfter } }
        : { key: "auth.errors.rateLimited" };
    }

    return { key: "auth.errors.server", requestId: error.requestId };
  }

  return { key: "auth.errors.unexpected" };
}
