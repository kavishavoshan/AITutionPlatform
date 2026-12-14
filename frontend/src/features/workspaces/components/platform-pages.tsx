"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import type { ReactNode } from "react";
import { Info } from "lucide-react";

import { WorkspaceShell } from "@/components/layouts/workspace-shell";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { buttonVariants } from "@/components/ui/button";
import { AccessDeniedState, PageNotFoundState } from "@/features/auth/components/auth-states";
import { RequireAuth } from "@/features/auth/components/require-auth";
import { RequirePlatformAccess } from "@/features/auth/components/require-platform-access";
import { ModuleCards, UpcomingModuleNotice } from "@/features/workspaces/components/module-cards";
import { useSession } from "@/hooks/auth/use-session";
import { hasPlatformPermission } from "@/lib/auth/permissions";
import {
  DASHBOARD_ICON,
  findPlatformModule,
  getPermittedPlatformModules,
  platformModulePath,
} from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";

function PlatformShell({ children }: { children: ReactNode }) {
  const { t } = useLocale();
  const { user } = useSession();
  const modules = getPermittedPlatformModules(user);

  return (
    <WorkspaceShell
      contextName={t("workspace.platformName")}
      contextLabel={t("workspace.platform")}
      sections={[
        {
          id: "platform",
          label: t("workspace.platform"),
          items: [
            {
              href: platformModulePath(),
              label: t("navigation.dashboard"),
              icon: DASHBOARD_ICON,
              exact: true,
            },
            ...modules.map((module) => ({
              href: platformModulePath(module.slug),
              label: t(module.labelKey),
              icon: module.icon,
            })),
          ],
        },
      ]}
    >
      {children}
    </WorkspaceShell>
  );
}

export function PlatformLayout({ children }: { children: ReactNode }) {
  return (
    <RequireAuth>
      <RequirePlatformAccess>
        <PlatformShell>{children}</PlatformShell>
      </RequirePlatformAccess>
    </RequireAuth>
  );
}

export function PlatformDashboardPage() {
  const { t } = useLocale();
  const { user } = useSession();

  return (
    <PageContainer>
      <PageHeader
        title={t("dashboard.platform.title")}
        description={t("dashboard.platform.description")}
      />
      <Alert>
        <Info aria-hidden="true" />
        <AlertDescription>{t("dashboard.platform.tenantDataNotice")}</AlertDescription>
      </Alert>
      <ModuleCards
        modules={getPermittedPlatformModules(user)}
        hrefFor={(module) => platformModulePath(module.slug)}
      />
    </PageContainer>
  );
}

export function PlatformModulePage() {
  const { t } = useLocale();
  const { user } = useSession();
  const params = useParams<{ module: string }>();
  const platformModule = findPlatformModule(params.module);

  const backLink = (
    <Link href={platformModulePath()} className={buttonVariants({ variant: "outline" })}>
      {t("navigation.backToDashboard")}
    </Link>
  );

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
        <AccessDeniedState action={backLink} />
      </PageContainer>
    );
  }

  const title = t(platformModule.labelKey);

  return (
    <PageContainer>
      <PageHeader title={title} description={t(platformModule.descriptionKey)} actions={backLink} />
      <UpcomingModuleNotice title={title} />
    </PageContainer>
  );
}
