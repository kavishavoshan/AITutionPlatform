import type { QueryClient, QueryKey } from "@tanstack/react-query";

import { advanceSessionGeneration } from "@/lib/auth/session-generation";
import { queryKeys } from "@/lib/query-keys";
import type { CurrentUser, SessionEndReason, SessionState } from "@/types/auth";

const SESSION_KEY = queryKeys.auth.session();

export function isSessionQueryKey(queryKey: QueryKey): boolean {
  return (
    queryKey.length === SESSION_KEY.length && queryKey.every((part, i) => part === SESSION_KEY[i])
  );
}

/** Public, user-independent queries that may survive authentication changes. */
function isPublicQueryKey(queryKey: QueryKey): boolean {
  return queryKey[0] === "system";
}

/** Any query containing user- or tenant-specific data. */
export function isPrivateQueryKey(queryKey: QueryKey): boolean {
  return !isSessionQueryKey(queryKey) && !isPublicQueryKey(queryKey);
}

export function getSessionState(client: QueryClient): SessionState | undefined {
  return client.getQueryData<SessionState>(SESSION_KEY);
}

/**
 * Cancels in-flight private requests before removing their cache entries so a
 * stale response cannot repopulate data that belongs to a previous user or
 * tenant.
 */
export async function clearPrivateQueries(client: QueryClient): Promise<void> {
  advanceSessionGeneration();

  const filters = {
    predicate: (query: { queryKey: QueryKey }) => isPrivateQueryKey(query.queryKey),
  };

  await client.cancelQueries(filters);

  client.removeQueries(filters);
}

/**
 * Removes cached data that belongs to tenants other than the active one:
 * tenant business data and other tenants' authorization contexts, so a
 * tenant is always revalidated by the backend when switching back to it.
 */
export async function clearOtherTenantQueries(
  client: QueryClient,
  activeTenant: { publicId: string; slug: string },
): Promise<void> {
  const filters = {
    predicate: (query: { queryKey: QueryKey }) => {
      const key = query.queryKey;

      if (key[0] === "tenant") {
        return key[1] !== activeTenant.publicId;
      }

      return key[0] === "auth" && key[3] === "tenant-context" && key[4] !== activeTenant.slug;
    },
  };

  await client.cancelQueries(filters);

  client.removeQueries(filters);
}

export async function setAuthenticatedSession(
  client: QueryClient,
  user: CurrentUser,
): Promise<void> {
  // An in-flight /auth/me started before login would otherwise resolve with
  // the pre-login 401 and overwrite the new session.
  await client.cancelQueries({ queryKey: SESSION_KEY, exact: true });

  await clearPrivateQueries(client);

  client.setQueryData<SessionState>(SESSION_KEY, { status: "authenticated", user });
}

export async function endSession(client: QueryClient, reason: SessionEndReason): Promise<void> {
  await client.cancelQueries({ queryKey: SESSION_KEY, exact: true });

  await clearPrivateQueries(client);

  client.setQueryData<SessionState>(SESSION_KEY, { status: "unauthenticated", reason });
}
