import { describe, expect, it } from "vitest";

import {
  canAccessPlatformWorkspace,
  canAccessTenantWorkspace,
  findTenantModule,
  getAccessibleTenantWorkspaces,
  getDefaultTenantWorkspace,
  getPermittedPlatformModules,
  getPermittedTenantModules,
  getWorkspaceEntryCount,
  resolveDefaultDestination,
  tenantWorkspacePath,
} from "@/lib/auth/workspaces";

import {
  PLATFORM_ADMIN_GRANTS,
  TENANT_A,
  TENANT_B,
  makeContext,
  makeUser,
} from "../../helpers/auth-fixtures";

describe("Default destination after sign-in", () => {
  it("selects the only tenant automatically", () => {
    expect(resolveDefaultDestination(makeUser({ tenants: [TENANT_A] }))).toBe("/t/alpha-tuition");
  });

  it("asks users with multiple tenants to choose", () => {
    expect(resolveDefaultDestination(makeUser({ tenants: [TENANT_A, TENANT_B] }))).toBe(
      "/workspaces",
    );
  });

  it("sends platform administrators without memberships to the platform", () => {
    expect(resolveDefaultDestination(makeUser({ ...PLATFORM_ADMIN_GRANTS, tenants: [] }))).toBe(
      "/platform-admin",
    );
  });

  it("asks platform administrators with tenant memberships to choose", () => {
    const user = makeUser({ ...PLATFORM_ADMIN_GRANTS, tenants: [TENANT_A] });

    expect(resolveDefaultDestination(user)).toBe("/workspaces");
    expect(getWorkspaceEntryCount(user)).toBe(2);
  });

  it("sends users without any workspace to the selection page (no-access state)", () => {
    expect(resolveDefaultDestination(makeUser({ tenants: [] }))).toBe("/workspaces");
  });
});

describe("Tenant workspaces", () => {
  it("maps roles to workspaces with owner > tutor > student preference", () => {
    const context = makeContext(["student", "tutor"]);

    expect(getAccessibleTenantWorkspaces(context)).toEqual(["tutor", "student"]);
    expect(getDefaultTenantWorkspace(context)).toBe("tutor");
    expect(getDefaultTenantWorkspace(makeContext(["tenant_owner", "tutor"]))).toBe("owner");
  });

  it("denies workspaces the user has no role for", () => {
    const student = makeContext(["student"]);

    expect(canAccessTenantWorkspace(student, "student")).toBe(true);
    expect(canAccessTenantWorkspace(student, "tutor")).toBe(false);
    expect(canAccessTenantWorkspace(student, "owner")).toBe(false);
    expect(getDefaultTenantWorkspace(makeContext([]))).toBeNull();
  });

  it("filters navigation by backend permissions", () => {
    const owner = getPermittedTenantModules(makeContext(["tenant_owner"]), "owner").map(
      (module) => module.slug,
    );
    expect(owner).toEqual([
      "tutors",
      "students",
      "subjects",
      "classes",
      "examinations",
      "marking",
      "results",
      "reports",
      "ai-usage",
      "settings",
    ]);

    const limited = { ...makeContext(["tutor"]), permissions: ["students.view" as const] };
    expect(getPermittedTenantModules(limited, "tutor").map((module) => module.slug)).toEqual([
      "students",
    ]);

    expect(
      getPermittedTenantModules(makeContext(["student"]), "student").map((module) => module.slug),
    ).toEqual(["classes", "examinations", "submissions", "results", "reports"]);
  });

  it("builds tenant-aware URLs", () => {
    expect(tenantWorkspacePath("alpha-tuition", "tutor", "students")).toBe(
      "/t/alpha-tuition/tutor/students",
    );
    expect(findTenantModule("student", "settings")).toBeNull();
  });
});

describe("Platform workspace", () => {
  it("requires the platform_admin role", () => {
    expect(canAccessPlatformWorkspace(makeUser(PLATFORM_ADMIN_GRANTS))).toBe(true);
    expect(canAccessPlatformWorkspace(makeUser())).toBe(false);
    expect(canAccessPlatformWorkspace(null)).toBe(false);
  });

  it("filters platform navigation by platform permissions", () => {
    const user = makeUser({
      platform_roles: ["platform_admin"],
      platform_permissions: ["platform.usage.view"],
    });

    expect(getPermittedPlatformModules(user).map((module) => module.slug)).toEqual(["usage"]);
  });
});
