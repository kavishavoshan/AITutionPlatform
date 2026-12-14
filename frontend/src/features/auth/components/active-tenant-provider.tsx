"use client";

import { createContext, useContext, type ReactNode } from "react";

import {
  hasPlatformPermission,
  hasTenantPermission,
  type PlatformPermission,
  type TenantPermission,
} from "@/lib/auth/permissions";
import { useSession } from "@/hooks/auth/use-session";
import type { TenantContext } from "@/types/auth";

const ActiveTenantContext = createContext<TenantContext | null>(null);

export function ActiveTenantProvider({
  context,
  children,
}: {
  context: TenantContext;
  children: ReactNode;
}) {
  return <ActiveTenantContext.Provider value={context}>{children}</ActiveTenantContext.Provider>;
}

/** The backend-validated tenant context, or null outside a tenant workspace. */
export function useActiveTenant(): TenantContext | null {
  return useContext(ActiveTenantContext);
}

/** Tenant permission check. Fails closed without a validated tenant context. */
export function useTenantPermission(permission: TenantPermission): boolean {
  return hasTenantPermission(useActiveTenant(), permission);
}

/** Platform permission check. Never influenced by tenant roles. */
export function usePlatformPermission(permission: PlatformPermission): boolean {
  const { user } = useSession();

  return hasPlatformPermission(user, permission);
}
