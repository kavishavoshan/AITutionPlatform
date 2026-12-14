"use client";

import { useEffect, type ReactNode } from "react";
import { useQueryClient } from "@tanstack/react-query";

import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import {
  AccessDeniedState,
  AuthErrorState,
  AuthLoadingState,
  FullPageState,
  TenantUnavailableState,
} from "@/features/auth/components/auth-states";
import { useTenantContext } from "@/hooks/auth/use-tenant-context";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { clearOtherTenantQueries } from "@/lib/auth/session-cache";
import { useLocale } from "@/providers/locale-provider";

/**
 * Validates the tenant in the URL against the backend before rendering any
 * tenant content. Fails closed on every non-success outcome.
 */
export function RequireTenantAccess({
  tenantSlug,
  children,
}: {
  tenantSlug: string;
  children: ReactNode;
}) {
  const { t } = useLocale();
  const client = useQueryClient();
  const tenant = useTenantContext(tenantSlug);
  const activePublicId = tenant.context?.tenant.public_id ?? null;
  const activeSlug = tenant.context?.tenant.slug ?? null;

  // Switching tenants clears other tenants' cached data.
  useEffect(() => {
    if (activePublicId && activeSlug) {
      void clearOtherTenantQueries(client, { publicId: activePublicId, slug: activeSlug });
    }
  }, [client, activePublicId, activeSlug]);

  switch (tenant.status) {
    case "ready":
      return tenant.context ? (
        <ActiveTenantProvider context={tenant.context}>{children}</ActiveTenantProvider>
      ) : null;
    case "unavailable":
      return (
        <FullPageState>
          <TenantUnavailableState />
        </FullPageState>
      );
    case "forbidden":
      return (
        <FullPageState>
          <AccessDeniedState />
        </FullPageState>
      );
    case "error":
      return (
        <FullPageState>
          <AuthErrorState
            message={getLoadErrorMessage(tenant.error)}
            onRetry={() => void tenant.refetch()}
          />
        </FullPageState>
      );
    default:
      // "loading" and "unauthenticated" (session ending; RequireAuth redirects).
      return (
        <FullPageState>
          <AuthLoadingState message={t("auth.state.loadingTenant")} />
        </FullPageState>
      );
  }
}
