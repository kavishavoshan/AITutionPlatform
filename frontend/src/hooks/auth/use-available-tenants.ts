"use client";

import { useQuery } from "@tanstack/react-query";

import { useSession } from "@/hooks/auth/use-session";
import { queryKeys } from "@/lib/query-keys";
import { getAvailableTenants } from "@/services/auth/auth-service";

export function useAvailableTenants() {
  const { user } = useSession();
  const userId = user?.public_id ?? "anonymous";

  return useQuery({
    queryKey: queryKeys.auth.tenants(userId),
    queryFn: ({ signal }) => getAvailableTenants(signal),
    enabled: user !== null,
    staleTime: 30_000,
    retry: false,
  });
}
