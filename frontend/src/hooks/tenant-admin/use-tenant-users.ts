"use client";

import { keepPreviousData, useQuery, useQueryClient } from "@tanstack/react-query";

import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import { useTenantMutation } from "@/hooks/tenant-admin/use-tenant-mutation";
import type { ManageableTenantRole } from "@/lib/tenant-admin/schemas";
import { queryKeys } from "@/lib/query-keys";
import {
  createTenantUser,
  getTenantUser,
  listTenantUsers,
  setTenantMembershipEnabled,
  setTenantUserRole,
  updateTutorProfile,
} from "@/services/tenant/users-service";
import type {
  CreateUserInput,
  CreatedTenantUser,
  TenantUser,
  TutorProfileInput,
  UserListFilters,
} from "@/types/tenant-admin";

export const USERS_PAGE_SIZE = 20;

function useTenantRef() {
  const context = useActiveTenant();

  return context
    ? { slug: context.tenant.slug, publicId: context.tenant.public_id }
    : { slug: "", publicId: "" };
}

export function useTenantUsers(filters: UserListFilters, enabled = true) {
  const tenant = useTenantRef();

  return useQuery({
    queryKey: queryKeys.tenantResourceList(tenant.publicId, "users", { ...filters }),
    queryFn: ({ signal }) => listTenantUsers(tenant.slug, filters, USERS_PAGE_SIZE, signal),
    enabled: enabled && tenant.slug !== "",
    placeholderData: keepPreviousData,
    staleTime: 15_000,
  });
}

export function useTenantUser(membershipPublicId: string) {
  const tenant = useTenantRef();

  return useQuery({
    queryKey: queryKeys.tenantResourceDetail(tenant.publicId, "users", membershipPublicId),
    queryFn: ({ signal }) => getTenantUser(tenant.slug, membershipPublicId, signal),
    enabled: tenant.slug !== "" && membershipPublicId !== "",
  });
}

function useApplyUser() {
  const client = useQueryClient();

  return (user: TenantUser, tenantPublicId: string) => {
    client.setQueryData(
      queryKeys.tenantResourceDetail(tenantPublicId, "users", user.membership_public_id),
      user,
    );
    void client.invalidateQueries({ queryKey: queryKeys.tenantResource(tenantPublicId, "users") });
  };
}

export function useCreateTenantUser() {
  const apply = useApplyUser();

  return useTenantMutation<CreatedTenantUser, CreateUserInput>({
    mutationFn: (tenant, input) => createTenantUser(tenant.slug, input),
    onCurrentSuccess: (created, scope) => apply(created.user, scope.tenantPublicId),
    // The response holds a one-time temporary password: do not keep it in
    // the mutation cache after the dialog unmounts.
    gcTime: 0,
  });
}

export function useUpdateTutorProfile(membershipPublicId: string) {
  const apply = useApplyUser();

  return useTenantMutation<TenantUser, TutorProfileInput>({
    mutationFn: (tenant, input) => updateTutorProfile(tenant.slug, membershipPublicId, input),
    onCurrentSuccess: (user, scope) => apply(user, scope.tenantPublicId),
  });
}

export function useSetTenantUserRole(membershipPublicId: string) {
  const apply = useApplyUser();

  return useTenantMutation<TenantUser, { role: ManageableTenantRole; assigned: boolean }>({
    mutationFn: (tenant, { role, assigned }) =>
      setTenantUserRole(tenant.slug, membershipPublicId, role, assigned),
    onCurrentSuccess: (user, scope) => apply(user, scope.tenantPublicId),
  });
}

export function useSetMembershipEnabled(membershipPublicId: string) {
  const apply = useApplyUser();

  return useTenantMutation<TenantUser, { enabled: boolean; reason?: string }>({
    mutationFn: (tenant, { enabled, reason }) =>
      setTenantMembershipEnabled(tenant.slug, membershipPublicId, enabled, reason),
    onCurrentSuccess: (user, scope) => apply(user, scope.tenantPublicId),
  });
}
