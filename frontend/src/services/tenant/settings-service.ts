import { apiClient } from "@/lib/api-client";
import { parseApiResponse } from "@/lib/api/parse-response";
import { tenantSettingsSchema, type TenantSettingsUpdate } from "@/lib/tenant-admin/schemas";
import type { TenantSettings } from "@/types/tenant-admin";

function settingsPath(tenantSlug: string) {
  return `/tenants/${encodeURIComponent(tenantSlug)}/settings`;
}

export async function getTenantSettings(
  tenantSlug: string,
  signal?: AbortSignal,
): Promise<TenantSettings> {
  const response = await apiClient.get<unknown>(settingsPath(tenantSlug), { signal });

  return parseApiResponse(response.data, tenantSettingsSchema).data;
}

export async function updateTenantSettings(
  tenantSlug: string,
  update: TenantSettingsUpdate,
): Promise<TenantSettings> {
  const response = await apiClient.patch<unknown>(settingsPath(tenantSlug), update);

  return parseApiResponse(response.data, tenantSettingsSchema).data;
}
