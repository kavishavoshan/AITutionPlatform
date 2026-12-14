"use client";

import { useQuery, useQueryClient, type QueryClient } from "@tanstack/react-query";

import { useIsHydrated } from "@/hooks/use-is-hydrated";
import { ApiError } from "@/lib/api/api-error";
import { getSessionState } from "@/lib/auth/session-cache";
import { queryKeys } from "@/lib/query-keys";
import { getCurrentUser } from "@/services/auth/auth-service";
import type { CurrentUser, SessionEndReason, SessionState } from "@/types/auth";

export const SESSION_STALE_TIME = 60_000;

/**
 * Resolves the session from /auth/me. Only an HTTP 401 is treated as a
 * confirmed unauthenticated state; network failures, malformed responses and
 * server errors are thrown so they surface as an error instead of a logout.
 */
export async function fetchSessionState(
  client: QueryClient,
  signal?: AbortSignal,
): Promise<SessionState> {
  try {
    const user = await getCurrentUser(signal);

    return { status: "authenticated", user };
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      const previous = getSessionState(client);

      // Losing a confirmed session means it expired (or was ended elsewhere).
      if (previous?.status === "authenticated") {
        return { status: "unauthenticated", reason: "expired" };
      }

      return {
        status: "unauthenticated",
        reason: previous?.status === "unauthenticated" ? previous.reason : null,
      };
    }

    throw error;
  }
}

export type SessionStatus = "loading" | "authenticated" | "unauthenticated" | "error";

export interface UseSessionResult {
  status: SessionStatus;
  user: CurrentUser | null;
  endReason: SessionEndReason | null;
  error: unknown;
  isRefreshing: boolean;
  refresh: () => Promise<unknown>;
}

export function useSession(): UseSessionResult {
  const client = useQueryClient();
  const isHydrated = useIsHydrated();

  const query = useQuery({
    queryKey: queryKeys.auth.session(),
    queryFn: ({ signal }) => fetchSessionState(client, signal),
    staleTime: SESSION_STALE_TIME,
    gcTime: Infinity,
    retry: false,
    // Revalidate when returning to the tab so sign-outs in other tabs are noticed.
    refetchOnWindowFocus: true,
  });

  const refresh = () => query.refetch();

  // Match the server-rendered markup until hydration completes; the session is
  // only ever known in the browser.
  if (!isHydrated) {
    return {
      status: "loading",
      user: null,
      endReason: null,
      error: null,
      isRefreshing: query.isFetching,
      refresh,
    };
  }

  // Keep the last confirmed session when a background refresh fails.
  if (query.data) {
    if (query.data.status === "authenticated") {
      return {
        status: "authenticated",
        user: query.data.user,
        endReason: null,
        error: query.error,
        isRefreshing: query.isFetching,
        refresh,
      };
    }

    return {
      status: "unauthenticated",
      user: null,
      endReason: query.data.reason,
      error: query.error,
      isRefreshing: query.isFetching,
      refresh,
    };
  }

  return {
    status: query.isError ? "error" : "loading",
    user: null,
    endReason: null,
    error: query.error,
    isRefreshing: query.isFetching,
    refresh,
  };
}
