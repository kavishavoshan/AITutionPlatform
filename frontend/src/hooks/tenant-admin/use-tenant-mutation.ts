"use client";

import { useMutation } from "@tanstack/react-query";

import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import {
  useGuardedMutationCache,
  type MutationScope,
} from "@/hooks/tenant-admin/use-guarded-mutation-cache";
import { ApiError } from "@/lib/api/api-error";
import { API_ERROR_CODES } from "@/constants/api-errors";

export interface TenantRef {
  slug: string;
  publicId: string;
}

export interface MutateCallbacks<TData> {
  onSuccess?: (data: TData) => void;
  onError?: (error: Error) => void;
  onSettled?: () => void;
}

interface TenantMutationOptions<TData, TInput> {
  mutationFn: (tenant: TenantRef, input: TInput) => Promise<TData>;
  /** Runs only if the session is unchanged; use scope.tenantPublicId for cache keys. */
  onCurrentSuccess?: (data: TData, scope: MutationScope & { tenantPublicId: string }) => void;
  gcTime?: number;
}

/**
 * Mutation bound to the tenant that is active when mutate() is called. The
 * tenant travels in the mutation variables, so a tenant switch while the
 * request is pending can neither redirect the request to another tenant nor
 * write its response into another tenant's cache.
 */
export function useTenantMutation<TData, TInput>({
  mutationFn,
  onCurrentSuccess,
  gcTime,
}: TenantMutationOptions<TData, TInput>) {
  const context = useActiveTenant();
  const cache = useGuardedMutationCache();

  const mutation = useMutation<TData, Error, { tenant: TenantRef; input: TInput }, MutationScope>({
    mutationFn: ({ tenant, input }) => mutationFn(tenant, input),
    onMutate: ({ tenant }) => cache.begin(tenant.publicId),
    onSuccess: (data, _variables, scope) => {
      if (cache.isCurrent(scope) && scope.tenantPublicId) {
        onCurrentSuccess?.(data, { ...scope, tenantPublicId: scope.tenantPublicId });
      }
    },
    gcTime,
  });

  const tenant: TenantRef | null = context
    ? { slug: context.tenant.slug, publicId: context.tenant.public_id }
    : null;

  /**
   * Starts the mutation for the current tenant. Per-call callbacks run only
   * while the calling component is still mounted (TanStack semantics) and
   * only if the session has not changed since the mutation started, so a
   * late response cannot show a notification, data or a temporary password
   * in another workspace, tenant or session.
   */
  const mutate = (input: TInput, callbacks: MutateCallbacks<TData> = {}) => {
    if (!tenant) {
      callbacks.onError?.(
        new ApiError("No tenant context.", { code: API_ERROR_CODES.NOT_FOUND, status: 404 }),
      );
      callbacks.onSettled?.();
      return;
    }

    mutation.mutate(
      { tenant, input },
      {
        onSuccess: (data, _variables, scope) => {
          if (cache.isCurrent(scope)) callbacks.onSuccess?.(data);
        },
        onError: (error, _variables, scope) => {
          if (scope === undefined || cache.isCurrent(scope)) callbacks.onError?.(error);
        },
        onSettled: () => callbacks.onSettled?.(),
      },
    );
  };

  return {
    mutate,
    isPending: mutation.isPending,
    error: mutation.error,
    reset: mutation.reset,
  };
}
