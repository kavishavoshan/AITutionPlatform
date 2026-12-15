"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import type { ReactNode } from "react";

import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Badge } from "@/components/ui/badge";
import { buttonVariants } from "@/components/ui/button";
import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import {
  AccessDeniedState,
  AuthLoadingState,
  FullPageState,
  PageNotFoundState,
} from "@/features/auth/components/auth-states";
import { ModuleCards, UpcomingModuleNotice } from "@/features/workspaces/components/module-cards";
import { useRedirect } from "@/hooks/auth/use-redirect";
import { useSession } from "@/hooks/auth/use-session";
import { hasTenantPermission } from "@/lib/auth/permissions";
import {
  TENANT_WORKSPACE_LABELS,
  findTenantModule,
  getDefaultTenantWorkspace,
  getPermittedTenantModules,
  isTenantWorkspace,
  tenantWorkspacePath,
  type TenantWorkspace,
} from "@/lib/auth/workspaces";
import type { TranslationKey } from "@/lib/i18n/messages/en";
import { useLocale } from "@/providers/locale-provider";

const DASHBOARD_COPY: Record<
  TenantWorkspace,
  { title: TranslationKey; description: TranslationKey }
> = {
  owner: { title: "dashboard.owner.title", description: "dashboard.owner.description" },
  tutor: { title: "dashboard.tutor.title", description: "dashboard.tutor.description" },
  student: { title: "dashboard.student.title", description: "dashboard.student.description" },
};

/** /t/[tenantSlug]: sends the user to their default authorized workspace. */
export function TenantEntryPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const workspace = getDefaultTenantWorkspace(context);
  const target = context && workspace ? tenantWorkspacePath(context.tenant.slug, workspace) : null;

  useRedirect(target);

  if (!target) {
    return (
      <FullPageState>
        <AccessDeniedState />
      </FullPageState>
    );
  }

  return (
    <FullPageState>
      <AuthLoadingState message={t("auth.state.openingWorkspace")} />
    </FullPageState>
  );
}

function useTenantWorkspaceParam(): TenantWorkspace | null {
  const params = useParams<{ workspace: string }>();

  return isTenantWorkspace(params.workspace) ? params.workspace : null;
}

export function TenantDashboardPage() {
  const { t } = useLocale();
  const { user } = useSession();
  const context = useActiveTenant();
  const workspace = useTenantWorkspaceParam();

  if (!context || !workspace) {
    return null;
  }

  const copy = DASHBOARD_COPY[workspace];
  const modules = getPermittedTenantModules(context, workspace);

  return (
    <PageContainer>
      <PageHeader
        title={t(copy.title)}
        description={t(copy.description, { tenant: context.tenant.name })}
        actions={<Badge variant="outline">{t(TENANT_WORKSPACE_LABELS[workspace])}</Badge>}
      />
      {user && (
        <p className="text-sm text-muted-foreground">
          {t("dashboard.welcome", { name: user.name })}
        </p>
      )}
      <ModuleCards
        modules={modules}
        hrefFor={(module) => tenantWorkspacePath(context.tenant.slug, workspace, module.slug)}
      />
    </PageContainer>
  );
}

function ModuleFrame({ children }: { children: ReactNode }) {
  return <PageContainer>{children}</PageContainer>;
}

export function TenantModulePage({ moduleSlug }: { moduleSlug?: string } = {}) {
  const { t } = useLocale();
  const context = useActiveTenant();
  const workspace = useTenantWorkspaceParam();
  const params = useParams<{ module: string }>();
  const slug = moduleSlug ?? params.module;

  if (!context || !workspace) {
    return null;
  }

  const workspaceModule = findTenantModule(workspace, slug);
  const dashboardHref = tenantWorkspacePath(context.tenant.slug, workspace);
  const backLink = (
    <Link href={dashboardHref} className={buttonVariants({ variant: "outline" })}>
      {t("navigation.backToDashboard")}
    </Link>
  );

  if (!workspaceModule) {
    return (
      <ModuleFrame>
        <PageNotFoundState />
      </ModuleFrame>
    );
  }

  // Direct URL navigation respects the backend-provided permission set.
  if (!hasTenantPermission(context, workspaceModule.permission)) {
    return (
      <ModuleFrame>
        <AccessDeniedState action={backLink} />
      </ModuleFrame>
    );
  }

  const title = t(workspaceModule.labelKey);

  return (
    <ModuleFrame>
      <PageHeader
        title={title}
        description={t(workspaceModule.descriptionKey)}
        actions={backLink}
      />
      <UpcomingModuleNotice title={title} />
    </ModuleFrame>
  );
}
