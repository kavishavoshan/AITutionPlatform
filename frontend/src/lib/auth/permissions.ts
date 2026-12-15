/**
 * Frontend mirror of the backend authorization catalog
 * (backend/app/Modules/Auth/Support/PermissionCatalog.php).
 *
 * These values drive interface visibility only. The backend remains the
 * authoritative enforcement layer for every protected operation.
 */

export const PLATFORM_ROLES = ["platform_admin"] as const;

export const TENANT_ROLES = ["tenant_owner", "tutor", "student"] as const;

export type PlatformRole = (typeof PLATFORM_ROLES)[number];

export type TenantRole = (typeof TENANT_ROLES)[number];

export const PLATFORM_PERMISSIONS = [
  "platform.tenants.view",
  "platform.tenants.manage",
  "platform.usage.view",
] as const;

export const TENANT_PERMISSIONS = [
  "tenant.settings.view",
  "tenant.settings.manage",
  "tenant.users.view",
  "tenant.users.manage",
  "students.view",
  "students.manage",
  "classes.view",
  "classes.manage",
  "academics.administer",
  "examinations.view",
  "examinations.manage",
  "marking_schemes.view",
  "marking_schemes.manage",
  "marking_schemes.approve",
  "submissions.view",
  "ai_marking.review",
  "ai_marking.correct",
  "results.view",
  "results.publish",
  "reports.view",
  "reports.export",
  "ai_usage.view",
  "ai_credentials.manage",
  "student.classes.view",
  "student.examinations.view",
  "student.submissions.create",
  "student.submissions.view",
  "student.results.view",
  "student.reports.download",
] as const;

export type PlatformPermission = (typeof PLATFORM_PERMISSIONS)[number];

export type TenantPermission = (typeof TENANT_PERMISSIONS)[number];

function includes<T extends string>(list: readonly T[], value: unknown): value is T {
  return typeof value === "string" && list.some((item) => item === value);
}

export function isPlatformRole(value: unknown): value is PlatformRole {
  return includes(PLATFORM_ROLES, value);
}

export function isTenantRole(value: unknown): value is TenantRole {
  return includes(TENANT_ROLES, value);
}

export function isPlatformPermission(value: unknown): value is PlatformPermission {
  return includes(PLATFORM_PERMISSIONS, value);
}

export function isTenantPermission(value: unknown): value is TenantPermission {
  return includes(TENANT_PERMISSIONS, value);
}

interface PlatformGrants {
  platform_roles: readonly PlatformRole[];
  platform_permissions: readonly PlatformPermission[];
}

interface TenantGrants {
  roles: readonly TenantRole[];
  permissions: readonly TenantPermission[];
}

/**
 * Platform permissions are evaluated only against platform grants.
 * Unknown permissions and tenant permissions are always denied.
 */
export function hasPlatformPermission(
  grants: PlatformGrants | null | undefined,
  permission: string,
): boolean {
  if (!grants || !isPlatformPermission(permission)) {
    return false;
  }

  return grants.platform_permissions.includes(permission);
}

/**
 * Tenant permissions are evaluated only against the backend-validated tenant
 * context. Unknown permissions and platform permissions are always denied.
 */
export function hasTenantPermission(
  grants: TenantGrants | null | undefined,
  permission: string,
): boolean {
  if (!grants || !isTenantPermission(permission)) {
    return false;
  }

  return grants.permissions.includes(permission);
}

export function hasPlatformRole(grants: PlatformGrants | null | undefined, role: string): boolean {
  if (!grants || !isPlatformRole(role)) {
    return false;
  }

  return grants.platform_roles.includes(role);
}

export function hasTenantRole(grants: TenantGrants | null | undefined, role: string): boolean {
  if (!grants || !isTenantRole(role)) {
    return false;
  }

  return grants.roles.includes(role);
}
