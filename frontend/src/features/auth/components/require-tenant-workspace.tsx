"use client";

import type { ReactNode } from "react";

import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import {
  AccessDeniedState,
  FullPageState,
  PageNotFoundState,
} from "@/features/auth/components/auth-states";
import { canAccessTenantWorkspace, isTenantWorkspace } from "@/lib/auth/workspaces";

/** Requires the tenant role associated with the requested workspace. */
export function RequireTenantWorkspace({
  workspace,
  children,
}: {
  workspace: string;
  children: ReactNode;
}) {
  const context = useActiveTenant();

  if (!isTenantWorkspace(workspace)) {
    return (
      <FullPageState>
        <PageNotFoundState />
      </FullPageState>
    );
  }

  if (!canAccessTenantWorkspace(context, workspace)) {
    return (
      <FullPageState>
        <AccessDeniedState />
      </FullPageState>
    );
  }

  return children;
}
