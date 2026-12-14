"use client";

import { keepPreviousData, useQuery } from "@tanstack/react-query";

import { useSession } from "@/hooks/auth/use-session";
import { queryKeys } from "@/lib/query-keys";
import {
  getPlatformTenant,
  listPlatformTenants,
  type PlatformTenantFilters,
} from "@/services/platform/tenants-service";

export const PLATFORM_TENANTS_PAGE_SIZE = 20;

export function usePlatformTenants(filters: PlatformTenantFilters) {
  const { user } = useSession();
  const userId = user?.public_id ?? "anonymous";

  return useQuery({
    queryKey: queryKeys.platform.tenants(userId, { ...filters }),
    queryFn: ({ signal }) => listPlatformTenants(filters, PLATFORM_TENANTS_PAGE_SIZE, signal),
    enabled: user !== null,
    placeholderData: keepPreviousData,
  });
}

export function usePlatformTenant(publicId: string) {
  const { user } = useSession();
  const userId = user?.public_id ?? "anonymous";

  return useQuery({
    queryKey: queryKeys.platform.tenant(userId, publicId),
    queryFn: ({ signal }) => getPlatformTenant(publicId, signal),
    enabled: user !== null && publicId !== "",
  });
}
