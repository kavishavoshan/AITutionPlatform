"use client";

import { useParams } from "next/navigation";
import type { ReactNode } from "react";

import { WorkspaceShell, type WorkspaceNavSection } from "@/components/layouts/workspace-shell";
import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import { RequireTenantWorkspace } from "@/features/auth/components/require-tenant-workspace";
import {
  DASHBOARD_ICON,
  TENANT_WORKSPACE_LABELS,
  getAccessibleTenantWorkspaces,
  getPermittedTenantModules,
  isTenantWorkspace,
  tenantWorkspacePath,
  type TenantWorkspace,
} from "@/lib/auth/workspaces";
import { Briefcase } from "lucide-react";
import { useLocale } from "@/providers/locale-provider";

function TenantWorkspaceShell({
  workspace,
  children,
}: {
  workspace: TenantWorkspace;
  children: ReactNode;
}) {
  const { t } = useLocale();
  const context = useActiveTenant();

  if (!context) {
    return null;
  }

  const slug = context.tenant.slug;
  const modules = getPermittedTenantModules(context, workspace);
  const workspaces = getAccessibleTenantWorkspaces(context);

  const sections: WorkspaceNavSection[] = [
    {
      id: "workspace",
      label: t(TENANT_WORKSPACE_LABELS[workspace]),
      items: [
        {
          href: tenantWorkspacePath(slug, workspace),
          label: t("navigation.dashboard"),
          icon: DASHBOARD_ICON,
          exact: true,
        },
        ...modules.map((module) => ({
          href: tenantWorkspacePath(slug, workspace, module.slug),
          label: t(module.labelKey),
          icon: module.icon,
        })),
      ],
    },
  ];

  if (workspaces.length > 1) {
    sections.push({
      id: "roles",
      label: t("navigation.yourRoles"),
      items: workspaces.map((item) => ({
        href: tenantWorkspacePath(slug, item),
        label: t(TENANT_WORKSPACE_LABELS[item]),
        icon: Briefcase,
      })),
    });
  }

  return (
    <WorkspaceShell
      contextName={context.tenant.name}
      contextLabel={t(TENANT_WORKSPACE_LABELS[workspace])}
      sections={sections}
    >
      {children}
    </WorkspaceShell>
  );
}

export function TenantWorkspaceLayout({ children }: { children: ReactNode }) {
  const params = useParams<{ workspace: string }>();
  const workspace = params.workspace;

  return (
    <RequireTenantWorkspace workspace={workspace}>
      {isTenantWorkspace(workspace) && (
        <TenantWorkspaceShell workspace={workspace}>{children}</TenantWorkspaceShell>
      )}
    </RequireTenantWorkspace>
  );
}
