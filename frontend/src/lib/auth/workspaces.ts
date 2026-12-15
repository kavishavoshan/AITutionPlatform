import type { LucideIcon } from "lucide-react";
import {
  BarChart3,
  BookOpen,
  ClipboardCheck,
  ClipboardList,
  Cpu,
  FileText,
  GraduationCap,
  LayoutDashboard,
  Library,
  Building2,
  Settings,
  UserCog,
  Users,
  Upload,
  Trophy,
} from "lucide-react";

import type { TranslationKey } from "@/lib/i18n/messages/en";
import {
  hasPlatformPermission,
  hasPlatformRole,
  hasTenantPermission,
  hasTenantRole,
  type PlatformPermission,
  type TenantPermission,
  type TenantRole,
} from "@/lib/auth/permissions";
import { PLATFORM_ADMIN_PATH, WORKSPACES_PATH } from "@/lib/auth/redirects";
import type { CurrentUser, TenantContext } from "@/types/auth";

export const TENANT_WORKSPACES = ["owner", "tutor", "student"] as const;

export type TenantWorkspace = (typeof TENANT_WORKSPACES)[number];

/** Role required to enter each tenant workspace, ordered by default preference. */
export const TENANT_WORKSPACE_ROLES: Record<TenantWorkspace, TenantRole> = {
  owner: "tenant_owner",
  tutor: "tutor",
  student: "student",
};

export const TENANT_WORKSPACE_LABELS: Record<TenantWorkspace, TranslationKey> = {
  owner: "workspace.owner",
  tutor: "workspace.tutor",
  student: "workspace.student",
};

export function isTenantWorkspace(value: unknown): value is TenantWorkspace {
  return typeof value === "string" && TENANT_WORKSPACES.some((workspace) => workspace === value);
}

export function canAccessTenantWorkspace(
  context: TenantContext | null | undefined,
  workspace: TenantWorkspace,
): boolean {
  return hasTenantRole(context, TENANT_WORKSPACE_ROLES[workspace]);
}

export function getAccessibleTenantWorkspaces(
  context: TenantContext | null | undefined,
): TenantWorkspace[] {
  return TENANT_WORKSPACES.filter((workspace) => canAccessTenantWorkspace(context, workspace));
}

export function getDefaultTenantWorkspace(
  context: TenantContext | null | undefined,
): TenantWorkspace | null {
  return getAccessibleTenantWorkspaces(context)[0] ?? null;
}

export function canAccessPlatformWorkspace(user: CurrentUser | null | undefined): boolean {
  return hasPlatformRole(user, "platform_admin");
}

export function tenantPath(tenantSlug: string): string {
  return `/t/${encodeURIComponent(tenantSlug)}`;
}

export function tenantWorkspacePath(
  tenantSlug: string,
  workspace: TenantWorkspace,
  moduleSlug?: string,
): string {
  const base = `${tenantPath(tenantSlug)}/${workspace}`;

  return moduleSlug ? `${base}/${encodeURIComponent(moduleSlug)}` : base;
}

export function platformModulePath(moduleSlug?: string): string {
  return moduleSlug
    ? `${PLATFORM_ADMIN_PATH}/${encodeURIComponent(moduleSlug)}`
    : PLATFORM_ADMIN_PATH;
}

/** Number of workspace entry points (platform + tenants) available to a user. */
export function getWorkspaceEntryCount(user: CurrentUser): number {
  return (canAccessPlatformWorkspace(user) ? 1 : 0) + user.tenants.length;
}

/**
 * Where to send a user after sign-in when no explicit return URL exists.
 * A single entry point is selected automatically; otherwise the user chooses.
 */
export function resolveDefaultDestination(user: CurrentUser): string {
  const isPlatformAdmin = canAccessPlatformWorkspace(user);

  if (isPlatformAdmin && user.tenants.length === 0) {
    return PLATFORM_ADMIN_PATH;
  }

  if (!isPlatformAdmin && user.tenants.length === 1 && user.tenants[0]) {
    return tenantPath(user.tenants[0].slug);
  }

  return WORKSPACES_PATH;
}

/**
 * Picks the post-login destination. A return URL is honoured only when it
 * points at a workspace the signed-in user can plausibly enter, so a
 * different user signing in on the same tab is not sent to the previous
 * user's tenant. This is a UX decision; the backend still authorizes access.
 */
export function resolvePostLoginDestination(user: CurrentUser, returnTo: string | null): string {
  if (!returnTo) {
    return resolveDefaultDestination(user);
  }

  const path = returnTo.split(/[?#]/)[0] ?? "";
  const tenantMatch = path.match(/^\/t\/([^/]+)/);

  if (tenantMatch) {
    let slug: string;

    try {
      slug = decodeURIComponent(tenantMatch[1] ?? "");
    } catch {
      return resolveDefaultDestination(user);
    }

    return user.tenants.some((tenant) => tenant.slug === slug)
      ? returnTo
      : resolveDefaultDestination(user);
  }

  if (path === PLATFORM_ADMIN_PATH || path.startsWith(`${PLATFORM_ADMIN_PATH}/`)) {
    return canAccessPlatformWorkspace(user) ? returnTo : resolveDefaultDestination(user);
  }

  return returnTo;
}

/* ------------------------------------------------------------------------ */
/* Navigation                                                                */
/* ------------------------------------------------------------------------ */

export interface WorkspaceModule<P extends string> {
  slug: string;
  labelKey: TranslationKey;
  descriptionKey: TranslationKey;
  icon: LucideIcon;
  permission: P;
}

export const TENANT_WORKSPACE_MODULES: Record<
  TenantWorkspace,
  readonly WorkspaceModule<TenantPermission>[]
> = {
  owner: [
    {
      slug: "tutors",
      labelKey: "navigation.tutors",
      descriptionKey: "module.tutors.description",
      icon: UserCog,
      permission: "tenant.users.view",
    },
    {
      slug: "students",
      labelKey: "navigation.students",
      descriptionKey: "module.students.description",
      icon: Users,
      permission: "students.view",
    },
    {
      slug: "subjects",
      labelKey: "navigation.subjects",
      descriptionKey: "module.subjects.description",
      icon: Library,
      permission: "academics.administer",
    },
    {
      slug: "classes",
      labelKey: "navigation.classes",
      descriptionKey: "module.classes.description",
      icon: BookOpen,
      permission: "classes.view",
    },
    {
      slug: "examinations",
      labelKey: "navigation.examinations",
      descriptionKey: "module.examinations.description",
      icon: ClipboardList,
      permission: "examinations.view",
    },
    {
      slug: "marking",
      labelKey: "navigation.marking",
      descriptionKey: "module.marking.description",
      icon: ClipboardCheck,
      permission: "ai_marking.review",
    },
    {
      slug: "results",
      labelKey: "navigation.results",
      descriptionKey: "module.results.description",
      icon: Trophy,
      permission: "results.view",
    },
    {
      slug: "reports",
      labelKey: "navigation.reports",
      descriptionKey: "module.reports.description",
      icon: BarChart3,
      permission: "reports.view",
    },
    {
      slug: "ai-usage",
      labelKey: "navigation.aiUsage",
      descriptionKey: "module.aiUsage.description",
      icon: Cpu,
      permission: "ai_usage.view",
    },
    {
      slug: "settings",
      labelKey: "navigation.settings",
      descriptionKey: "module.settings.description",
      icon: Settings,
      permission: "tenant.settings.view",
    },
  ],
  tutor: [
    {
      slug: "students",
      labelKey: "navigation.students",
      descriptionKey: "module.students.description",
      icon: Users,
      permission: "students.view",
    },
    {
      slug: "classes",
      labelKey: "navigation.classes",
      descriptionKey: "module.classes.description",
      icon: BookOpen,
      permission: "classes.view",
    },
    {
      slug: "examinations",
      labelKey: "navigation.examinations",
      descriptionKey: "module.examinations.description",
      icon: ClipboardList,
      permission: "examinations.view",
    },
    {
      slug: "marking",
      labelKey: "navigation.marking",
      descriptionKey: "module.marking.description",
      icon: ClipboardCheck,
      permission: "ai_marking.review",
    },
    {
      slug: "results",
      labelKey: "navigation.results",
      descriptionKey: "module.results.description",
      icon: Trophy,
      permission: "results.view",
    },
    {
      slug: "reports",
      labelKey: "navigation.reports",
      descriptionKey: "module.reports.description",
      icon: BarChart3,
      permission: "reports.view",
    },
  ],
  student: [
    {
      slug: "classes",
      labelKey: "navigation.myClasses",
      descriptionKey: "module.studentClasses.description",
      icon: BookOpen,
      permission: "student.classes.view",
    },
    {
      slug: "examinations",
      labelKey: "navigation.myExaminations",
      descriptionKey: "module.studentExaminations.description",
      icon: GraduationCap,
      permission: "student.examinations.view",
    },
    {
      slug: "submissions",
      labelKey: "navigation.submissions",
      descriptionKey: "module.submissions.description",
      icon: Upload,
      permission: "student.submissions.view",
    },
    {
      slug: "results",
      labelKey: "navigation.myResults",
      descriptionKey: "module.studentResults.description",
      icon: Trophy,
      permission: "student.results.view",
    },
    {
      slug: "reports",
      labelKey: "navigation.myReports",
      descriptionKey: "module.studentReports.description",
      icon: FileText,
      permission: "student.reports.download",
    },
  ],
};

export const PLATFORM_MODULES: readonly WorkspaceModule<PlatformPermission>[] = [
  {
    slug: "tenants",
    labelKey: "navigation.platformTenants",
    descriptionKey: "module.platformTenants.description",
    icon: Building2,
    permission: "platform.tenants.view",
  },
  {
    slug: "usage",
    labelKey: "navigation.platformUsage",
    descriptionKey: "module.platformUsage.description",
    icon: BarChart3,
    permission: "platform.usage.view",
  },
];

export const DASHBOARD_ICON = LayoutDashboard;

export function findTenantModule(
  workspace: TenantWorkspace,
  moduleSlug: string,
): WorkspaceModule<TenantPermission> | null {
  return TENANT_WORKSPACE_MODULES[workspace].find((module) => module.slug === moduleSlug) ?? null;
}

export function findPlatformModule(moduleSlug: string): WorkspaceModule<PlatformPermission> | null {
  return PLATFORM_MODULES.find((module) => module.slug === moduleSlug) ?? null;
}

export function getPermittedTenantModules(
  context: TenantContext | null | undefined,
  workspace: TenantWorkspace,
): WorkspaceModule<TenantPermission>[] {
  return TENANT_WORKSPACE_MODULES[workspace].filter((module) =>
    hasTenantPermission(context, module.permission),
  );
}

export function getPermittedPlatformModules(
  user: CurrentUser | null | undefined,
): WorkspaceModule<PlatformPermission>[] {
  return PLATFORM_MODULES.filter((module) => hasPlatformPermission(user, module.permission));
}
