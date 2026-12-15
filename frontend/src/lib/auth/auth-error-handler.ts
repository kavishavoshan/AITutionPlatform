import type { QueryClient, QueryKey } from "@tanstack/react-query";

import { ApiError } from "@/lib/api/api-error";
import { endSession, getSessionState, isSessionQueryKey } from "@/lib/auth/session-cache";
import { isFromCurrentSession } from "@/lib/auth/session-generation";
import { queryKeys } from "@/lib/query-keys";

export const PASSWORD_CHANGE_REQUIRED = "PASSWORD_CHANGE_REQUIRED";

/** Mutation/query meta flag for requests that handle authentication errors themselves. */
export const SKIP_GLOBAL_AUTH_HANDLING = "skipGlobalAuthHandling";

interface AuthErrorSource {
  queryKey?: QueryKey;
  meta?: Record<string, unknown>;
}

/**
 * Central reaction to authentication-related API failures.
 *
 * - 401 on a private request while signed in: the backend no longer recognises
 *   the session, so the session is ended locally ("expired") and private caches
 *   are cleared.
 * - 419: CSRF/session state is uncertain. The session is revalidated through
 *   /auth/me instead of logging out; the failed request is never replayed.
 * - 403, 404, 429, 5xx and network failures never end the session.
 */
export function handleGlobalAuthError(
  client: QueryClient,
  error: unknown,
  source: AuthErrorSource,
): void {
  if (!(error instanceof ApiError)) {
    return;
  }

  if (source.meta?.[SKIP_GLOBAL_AUTH_HANDLING] === true) {
    return;
  }

  if (source.queryKey && isSessionQueryKey(source.queryKey)) {
    return;
  }

  // A late response from a previous session must not affect the current one.
  if (!isFromCurrentSession(error)) {
    return;
  }

  if (error.status === 401) {
    if (getSessionState(client)?.status === "authenticated") {
      void endSession(client, "expired");
    }

    return;
  }

  // An account with a pending forced password change: revalidate the
  // session so the app routes the user to the password change page.
  if (error.status === 403 && error.code === PASSWORD_CHANGE_REQUIRED) {
    void client.invalidateQueries({ queryKey: queryKeys.auth.session(), exact: true });
    return;
  }

  if (error.status === 419) {
    void client.invalidateQueries({ queryKey: queryKeys.auth.session(), exact: true });
  }
}
