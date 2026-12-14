import { apiClient } from "@/lib/api-client";
import { parseApiResponse, parsePaginatedApiResponse } from "@/lib/api/parse-response";
import {
  createdTenantUserSchema,
  tenantUserSchema,
  type ManageableTenantRole,
} from "@/lib/tenant-admin/schemas";
import type { PaginationMeta } from "@/types/api";
import type {
  CreateUserInput,
  CreatedTenantUser,
  TenantUser,
  TutorProfileInput,
  UserListFilters,
} from "@/types/tenant-admin";

export interface TenantUserPage {
  users: TenantUser[];
  pagination: PaginationMeta;
}

function usersPath(tenantSlug: string, membershipPublicId?: string, suffix = "") {
  const base = `/tenants/${encodeURIComponent(tenantSlug)}/users`;

  return membershipPublicId ? `${base}/${encodeURIComponent(membershipPublicId)}${suffix}` : base;
}

const emptyToNull = (value: string) => (value === "" ? null : value);

export async function listTenantUsers(
  tenantSlug: string,
  filters: UserListFilters,
  perPage: number,
  signal?: AbortSignal,
): Promise<TenantUserPage> {
  const params: Record<string, string | number> = { page: filters.page, per_page: perPage };

  if (filters.search.trim() !== "") params.search = filters.search.trim();
  if (filters.role !== "all") params.role = filters.role;
  if (filters.status !== "all") params.status = filters.status;

  const response = await apiClient.get<unknown>(usersPath(tenantSlug), { params, signal });
  const parsed = parsePaginatedApiResponse(response.data, tenantUserSchema);

  return { users: parsed.items, pagination: parsed.pagination };
}

export async function getTenantUser(
  tenantSlug: string,
  membershipPublicId: string,
  signal?: AbortSignal,
): Promise<TenantUser> {
  const response = await apiClient.get<unknown>(usersPath(tenantSlug, membershipPublicId), {
    signal,
  });

  return parseApiResponse(response.data, tenantUserSchema).data;
}

export async function createTenantUser(
  tenantSlug: string,
  input: CreateUserInput,
): Promise<CreatedTenantUser> {
  const response = await apiClient.post<unknown>(usersPath(tenantSlug), {
    name: input.name,
    email: input.email,
    role: input.role,
    contact_phone: emptyToNull(input.contact_phone),
    bio: emptyToNull(input.bio),
  });

  return parseApiResponse(response.data, createdTenantUserSchema).data;
}

export async function updateTutorProfile(
  tenantSlug: string,
  membershipPublicId: string,
  input: TutorProfileInput,
): Promise<TenantUser> {
  const response = await apiClient.patch<unknown>(
    usersPath(tenantSlug, membershipPublicId, "/profile"),
    {
      display_name: input.display_name,
      contact_phone: emptyToNull(input.contact_phone),
      bio: emptyToNull(input.bio),
    },
  );

  return parseApiResponse(response.data, tenantUserSchema).data;
}

export async function setTenantUserRole(
  tenantSlug: string,
  membershipPublicId: string,
  role: ManageableTenantRole,
  assigned: boolean,
): Promise<TenantUser> {
  const path = usersPath(tenantSlug, membershipPublicId, `/roles/${role}`);
  const response = assigned
    ? await apiClient.put<unknown>(path)
    : await apiClient.delete<unknown>(path);

  return parseApiResponse(response.data, tenantUserSchema).data;
}

export async function setTenantMembershipEnabled(
  tenantSlug: string,
  membershipPublicId: string,
  enabled: boolean,
  reason?: string,
): Promise<TenantUser> {
  const response = enabled
    ? await apiClient.post<unknown>(usersPath(tenantSlug, membershipPublicId, "/enable"))
    : await apiClient.post<unknown>(usersPath(tenantSlug, membershipPublicId, "/disable"), {
        reason: reason && reason.trim() !== "" ? reason.trim() : null,
      });

  return parseApiResponse(response.data, tenantUserSchema).data;
}
