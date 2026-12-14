"use client";

import type { ReactNode } from "react";

import {
  usePlatformPermission,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import type { PlatformPermission, TenantPermission } from "@/lib/auth/permissions";

interface GateProps<P> {
  permission: P;
  children: ReactNode;
  fallback?: ReactNode;
}

/** Renders children only when the active tenant context grants the permission. */
export function TenantPermissionGate({
  permission,
  children,
  fallback = null,
}: GateProps<TenantPermission>) {
  return useTenantPermission(permission) ? children : fallback;
}

/** Renders children only when the signed-in user holds the platform permission. */
export function PlatformPermissionGate({
  permission,
  children,
  fallback = null,
}: GateProps<PlatformPermission>) {
  return usePlatformPermission(permission) ? children : fallback;
}
