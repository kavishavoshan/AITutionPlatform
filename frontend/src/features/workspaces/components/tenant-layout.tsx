"use client";

import { useParams } from "next/navigation";
import type { ReactNode } from "react";

import { RequireAuth } from "@/features/auth/components/require-auth";
import { RequireTenantAccess } from "@/features/auth/components/require-tenant-access";

/** /t/[tenantSlug]/*: authentication, then backend tenant validation. */
export function TenantLayout({ children }: { children: ReactNode }) {
  const params = useParams<{ tenantSlug: string }>();

  return (
    <RequireAuth>
      <RequireTenantAccess key={params.tenantSlug} tenantSlug={params.tenantSlug}>
        {children}
      </RequireTenantAccess>
    </RequireAuth>
  );
}
