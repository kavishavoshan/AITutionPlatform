"use client";

import type { ReactNode } from "react";

import { AccessDeniedState, FullPageState } from "@/features/auth/components/auth-states";
import { useSession } from "@/hooks/auth/use-session";
import { canAccessPlatformWorkspace } from "@/lib/auth/workspaces";

/** Requires the platform_admin platform role. Tenant roles never qualify. */
export function RequirePlatformAccess({ children }: { children: ReactNode }) {
  const { user } = useSession();

  if (!canAccessPlatformWorkspace(user)) {
    return (
      <FullPageState>
        <AccessDeniedState />
      </FullPageState>
    );
  }

  return children;
}
