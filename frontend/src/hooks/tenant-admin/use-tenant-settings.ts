"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";

import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import { useSession } from "@/hooks/auth/use-session";
import { useTenantMutation } from "@/hooks/tenant-admin/use-tenant-mutation";
import type { TenantSettingsUpdate } from "@/lib/tenant-admin/schemas";
import { queryKeys } from "@/lib/query-keys";
import { getTenantSettings, updateTenantSettings } from "@/services/tenant/settings-service";
import type { TenantSettings } from "@/types/tenant-admin";

export function useTenantSettings() {
  const context = useActiveTenant();
  const slug = context?.tenant.slug ?? "";
  const publicId = context?.tenant.public_id ?? "";

  return useQuery({
    queryKey: queryKeys.tenantResource(publicId, "settings"),
    queryFn: ({ signal }) => getTenantSettings(slug, signal),
    enabled: slug !== "",
    staleTime: 30_000,
  });
}

export function useUpdateTenantSettings() {
  const client = useQueryClient();
  const { user } = useSession();

  return useTenantMutation<TenantSettings, TenantSettingsUpdate>({
    mutationFn: (tenant, update) => updateTenantSettings(tenant.slug, update),
    onCurrentSuccess: (settings, scope) => {
      client.setQueryData(queryKeys.tenantResource(scope.tenantPublicId, "settings"), settings);

      // Name changes appear in the workspace header (tenant context).
      if (user) {
        void client.invalidateQueries({
          queryKey: queryKeys.auth.tenantContext(user.public_id, settings.tenant.slug),
        });
        void client.invalidateQueries({ queryKey: queryKeys.auth.tenants(user.public_id) });
      }
    },
  });
}
