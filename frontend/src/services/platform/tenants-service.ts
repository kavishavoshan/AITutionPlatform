import { apiClient } from "@/lib/api-client";
import { parseApiResponse, parsePaginatedApiResponse } from "@/lib/api/parse-response";
import { platformTenantDetailSchema, platformTenantSchema } from "@/lib/tenant-admin/schemas";
import type { PaginationMeta } from "@/types/api";
import type { PlatformTenant, PlatformTenantDetail } from "@/types/tenant-admin";

export interface PlatformTenantFilters {
  search: string;
  status: "all" | "active" | "suspended" | "closed";
  page: number;
}

export async function listPlatformTenants(
  filters: PlatformTenantFilters,
  perPage: number,
  signal?: AbortSignal,
): Promise<{ tenants: PlatformTenant[]; pagination: PaginationMeta }> {
  const params: Record<string, string | number> = { page: filters.page, per_page: perPage };

  if (filters.search.trim() !== "") params.search = filters.search.trim();
  if (filters.status !== "all") params.status = filters.status;

  const response = await apiClient.get<unknown>("/platform/tenants", { params, signal });
  const parsed = parsePaginatedApiResponse(response.data, platformTenantSchema);

  return { tenants: parsed.items, pagination: parsed.pagination };
}

export async function getPlatformTenant(
  publicId: string,
  signal?: AbortSignal,
): Promise<PlatformTenantDetail> {
  const response = await apiClient.get<unknown>(
    `/platform/tenants/${encodeURIComponent(publicId)}`,
    { signal },
  );

  return parseApiResponse(response.data, platformTenantDetailSchema).data;
}
