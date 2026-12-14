"use client";

import { useQuery } from "@tanstack/react-query";

import { queryKeys } from "@/lib/query-keys";
import { getApiHealth } from "@/services/system/health-service";

export function useApiHealth() {
  return useQuery({
    queryKey: queryKeys.system.health(),
    queryFn: ({ signal }) => getApiHealth(signal),
    staleTime: 30_000,
    retry: false,
    refetchOnWindowFocus: false,
  });
}
