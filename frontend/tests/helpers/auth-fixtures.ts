import type { CurrentUser, TenantContext, TenantMembership } from "@/types/auth";

export const REQUEST_ID = "01KCEXAMPPE0000000000000AA";

export const TENANT_A: TenantMembership = {
  public_id: "01KCTENANTA000000000000000",
  name: "Alpha Tuition",
  slug: "alpha-tuition",
  membership_public_id: "01KCMEMBERA000000000000000",
};

export const TENANT_B: TenantMembership = {
  public_id: "01KCTENANTB000000000000000",
  name: "Beta Academy",
  slug: "beta-academy",
  membership_public_id: "01KCMEMBERB000000000000000",
};

export function makeUser(overrides: Partial<CurrentUser> = {}): CurrentUser {
  return {
    public_id: "01KCDSER000000000000000001",
    name: "Nimal Perera",
    email: "nimal@example.com",
    email_verified: true,
    must_change_password: false,
    platform_roles: [],
    platform_permissions: [],
    tenants: [TENANT_A],
    ...overrides,
  };
}

export const PLATFORM_ADMIN_GRANTS: Pick<CurrentUser, "platform_roles" | "platform_permissions"> = {
  platform_roles: ["platform_admin"],
  platform_permissions: ["platform.tenants.view", "platform.tenants.manage", "platform.usage.view"],
};

const TUTOR_PERMISSIONS: TenantContext["permissions"] = [
  "students.view",
  "students.manage",
  "classes.view",
  "classes.manage",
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
];

export const ROLE_PERMISSIONS: Record<
  TenantContext["roles"][number],
  TenantContext["permissions"]
> = {
  tenant_owner: [
    ...TUTOR_PERMISSIONS,
    "tenant.settings.view",
    "tenant.settings.manage",
    "tenant.users.view",
    "tenant.users.manage",
    "academics.administer",
    "ai_usage.view",
    "ai_credentials.manage",
  ],
  tutor: TUTOR_PERMISSIONS,
  student: [
    "student.classes.view",
    "student.examinations.view",
    "student.submissions.create",
    "student.submissions.view",
    "student.results.view",
    "student.reports.download",
  ],
};

export function makeContext(
  roles: TenantContext["roles"],
  tenant: TenantMembership = TENANT_A,
): TenantContext {
  const permissions = Array.from(new Set(roles.flatMap((role) => ROLE_PERMISSIONS[role])));

  return {
    tenant: { public_id: tenant.public_id, name: tenant.name, slug: tenant.slug },
    membership_public_id: tenant.membership_public_id,
    roles,
    permissions,
  };
}

/** Raw backend envelope helpers (snake_case, as returned by Laravel). */
export function successEnvelope<T>(data: T, message = "Request completed successfully.") {
  return { success: true, message, data, meta: null, errors: null, request_id: REQUEST_ID };
}

export function errorEnvelope(
  code: string,
  message: string,
  fields: Record<string, string[]> | null = null,
) {
  return {
    success: false,
    message,
    data: null,
    meta: null,
    errors: { code, fields },
    request_id: REQUEST_ID,
  };
}
