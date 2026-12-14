"use client";

import { useQueryClient, type QueryKey } from "@tanstack/react-query";

import { getSessionGeneration } from "@/lib/auth/session-generation";

export interface MutationScope {
  generation: number;
  /** Tenant the mutation was started for (public id), if tenant-scoped. */
  tenantPublicId: string | null;
}

/**
 * Cache helpers for administrative mutations. A mutation records the session
 * generation and tenant when it starts (onMutate). Its success handler only
 * touches the cache if no sign-out, sign-in, expiry or user change happened
 * meanwhile, and only under keys built from the recorded tenant, so a late
 * response can never repopulate another session's or tenant's cache.
 */
export function useGuardedMutationCache() {
  const client = useQueryClient();
  const isCurrent = (scope: MutationScope | undefined): scope is MutationScope =>
    scope !== undefined && scope.generation === getSessionGeneration();

  return {
    begin(tenantPublicId: string | null = null): MutationScope {
      return { generation: getSessionGeneration(), tenantPublicId };
    },
    isCurrent,
    setIfCurrent<T>(scope: MutationScope | undefined, queryKey: QueryKey, data: T): void {
      if (isCurrent(scope)) {
        client.setQueryData(queryKey, data);
      }
    },
    invalidateIfCurrent(scope: MutationScope | undefined, queryKey: QueryKey): void {
      if (isCurrent(scope)) {
        void client.invalidateQueries({ queryKey });
      }
    },
  };
}
