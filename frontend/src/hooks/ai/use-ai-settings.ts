"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";

import { academicKey, useAcademicScope } from "@/hooks/academics/use-academics";
import { useTenantMutation } from "@/hooks/tenant-admin/use-tenant-mutation";
import {
  getAiSettings,
  removeAiCredential,
  replaceAiCredential,
  updateAiSettings,
} from "@/services/tenant/ai-settings-service";
import type { AiSettings } from "@/types/exams";

const RESOURCE = "ai-settings";

/** Owner-only AI settings, scoped to the tenant and user like other tenant data. */
export function useAiSettings(enabled: boolean) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCE, "self"),
    queryFn: ({ signal }) => getAiSettings(scope.slug, signal),
    enabled: enabled && scope.slug !== "",
  });
}

function useApply() {
  const client = useQueryClient();
  const { userId } = useAcademicScope();

  return (settings: AiSettings, tenantPublicId: string) => {
    client.setQueryData(
      academicKey({ publicId: tenantPublicId, userId }, RESOURCE, "self"),
      settings,
    );
  };
}

export function useUpdateAiSettings() {
  const apply = useApply();
  return useTenantMutation<AiSettings, Parameters<typeof updateAiSettings>[1]>({
    mutationFn: (tenant, input) => updateAiSettings(tenant.slug, input),
    onCurrentSuccess: (settings, scope) => apply(settings, scope.tenantPublicId),
  });
}

export function useReplaceAiCredential() {
  const apply = useApply();
  return useTenantMutation<AiSettings, string>({
    mutationFn: (tenant, apiKey) => replaceAiCredential(tenant.slug, apiKey),
    onCurrentSuccess: (settings, scope) => apply(settings, scope.tenantPublicId),
    // The submitted key is part of the mutation variables: drop it from the cache at once.
    gcTime: 0,
  });
}

export function useRemoveAiCredential() {
  const apply = useApply();
  return useTenantMutation<AiSettings, void>({
    mutationFn: (tenant) => removeAiCredential(tenant.slug),
    onCurrentSuccess: (settings, scope) => apply(settings, scope.tenantPublicId),
  });
}
