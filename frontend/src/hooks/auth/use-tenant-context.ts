"use client";

import { useQuery } from "@tanstack/react-query";

import { useSession } from "@/hooks/auth/use-session";
import { ApiError } from "@/lib/api/api-error";
import { isValidTenantSlug } from "@/lib/auth/schemas";
import { queryKeys } from "@/lib/query-keys";
import { getTenantContext } from "@/services/auth/auth-service";
import type { TenantContext } from "@/types/auth";

export type TenantContextStatus =
  "loading" | "ready" | "unavailable" | "forbidden" | "unauthenticated" | "error";

export interface UseTenantContextResult {
  status: TenantContextStatus;
  context: TenantContext | null;
  error: unknown;
  refetch: () => Promise<unknown>;
}

export function classifyTenantContextError(error: unknown): TenantContextStatus {
  if (error instanceof ApiError) {
    if (error.status === 404) return "unavailable";
    if (error.status === 403) return "forbidden";
    if (error.status === 401) return "unauthenticated";
  }

  return "error";
}

/**
 * Loads and validates the tenant context from the backend. The tenant slug
 * from the URL is never trusted on its own: access is granted only after the
 * backend confirms an active membership for the signed-in user.
 */
export function useTenantContext(tenantSlug: string): UseTenantContextResult {
  const { user } = useSession();
  const validSlug = isValidTenantSlug(tenantSlug);

  const query = useQuery({
    queryKey: queryKeys.auth.tenantContext(user?.public_id ?? "anonymous", tenantSlug),
    queryFn: ({ signal }) => getTenantContext(tenantSlug, signal),
    enabled: user !== null && validSlug,
    staleTime: 60_000,
    retry: false,
  });

  const refetch = () => query.refetch();

  if (!validSlug) {
    return { status: "unavailable", context: null, error: null, refetch };
  }

  // Fail closed: cached data is only used while no error has been reported.
  if (query.isError) {
    return {
      status: classifyTenantContextError(query.error),
      context: null,
      error: query.error,
      refetch,
    };
  }

  if (query.data) {
    return { status: "ready", context: query.data, error: null, refetch };
  }

  return { status: "loading", context: null, error: null, refetch };
}
