"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import type { ReactNode } from "react";

import { PageContainer } from "@/components/layouts/page-container";
import { buttonVariants } from "@/components/ui/button";
import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import { AccessDeniedState, PageNotFoundState } from "@/features/auth/components/auth-states";
import { useSession } from "@/hooks/auth/use-session";
import { hasPlatformPermission, hasTenantPermission } from "@/lib/auth/permissions";
import {
  findPlatformModule,
  findTenantModule,
  isTenantWorkspace,
  platformModulePath,
  tenantWorkspacePath,
} from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";

/**
 * Renders a dedicated tenant module page only when the module belongs to the
 * current workspace and the backend-provided permission set grants it.
 * Backend authorization still applies to every request the page makes.
 */
export function TenantModuleGate({
  moduleSlug,
  children,
}: {
  moduleSlug: string;
  children: ReactNode;
}) {
  const { t } = useLocale();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : null;

  if (!context || !workspace) {
    return null;
  }

  const workspaceModule = findTenantModule(workspace, moduleSlug);

  if (!workspaceModule) {
    return (
      <PageContainer>
        <PageNotFoundState />
      </PageContainer>
    );
  }

  if (!hasTenantPermission(context, workspaceModule.permission)) {
    return (
      <PageContainer>
        <AccessDeniedState
          action={
            <Link
              href={tenantWorkspacePath(context.tenant.slug, workspace)}
              className={buttonVariants({ variant: "outline" })}
            >
              {t("navigation.backToDashboard")}
            </Link>
          }
        />
      </PageContainer>
    );
  }

  return children;
}

export function PlatformModuleGate({
  moduleSlug,
  children,
}: {
  moduleSlug: string;
  children: ReactNode;
}) {
  const { t } = useLocale();
  const { user } = useSession();
  const platformModule = findPlatformModule(moduleSlug);

  if (!platformModule) {
    return (
      <PageContainer>
        <PageNotFoundState />
      </PageContainer>
    );
  }

  if (!hasPlatformPermission(user, platformModule.permission)) {
    return (
      <PageContainer>
        <AccessDeniedState
          action={
            <Link href={platformModulePath()} className={buttonVariants({ variant: "outline" })}>
              {t("navigation.backToDashboard")}
            </Link>
          }
        />
      </PageContainer>
    );
  }

  return children;
}
