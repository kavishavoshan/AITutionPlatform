import { describe, expect, it } from "vitest";

import {
  hasPlatformPermission,
  hasPlatformRole,
  hasTenantPermission,
  hasTenantRole,
} from "@/lib/auth/permissions";

import { PLATFORM_ADMIN_GRANTS, makeContext, makeUser } from "../../helpers/auth-fixtures";

describe("Permission resolution", () => {
  const admin = makeUser(PLATFORM_ADMIN_GRANTS);
  const tutorContext = makeContext(["tutor"]);

  it("grants platform permissions only from platform grants", () => {
    expect(hasPlatformPermission(admin, "platform.tenants.view")).toBe(true);
    expect(hasPlatformPermission(makeUser(), "platform.tenants.view")).toBe(false);
  });

  it("never treats platform permissions as tenant permissions", () => {
    expect(hasTenantPermission(tutorContext, "platform.tenants.view")).toBe(false);
    expect(hasPlatformPermission(admin, "students.view")).toBe(false);
  });

  it("platform administrators gain no tenant permissions without a tenant context", () => {
    expect(hasTenantPermission(null, "students.view")).toBe(false);
    expect(hasTenantRole(null, "tenant_owner")).toBe(false);
  });

  it("evaluates tenant permissions against the tenant context", () => {
    expect(hasTenantPermission(tutorContext, "students.view")).toBe(true);
    expect(hasTenantPermission(tutorContext, "tenant.settings.view")).toBe(false);
    expect(hasTenantPermission(makeContext(["student"]), "students.view")).toBe(false);
  });

  it("denies unknown permissions and roles, even if present in grants", () => {
    const context = { ...tutorContext, permissions: [...tutorContext.permissions] };

    expect(hasTenantPermission(context, "students.delete_everything")).toBe(false);
    expect(hasTenantPermission(context, "")).toBe(false);
    expect(hasPlatformPermission(admin, "platform.root")).toBe(false);
    expect(hasPlatformRole(admin, "root")).toBe(false);
    expect(hasTenantRole(tutorContext, "admin")).toBe(false);
  });

  it("fails closed without grants", () => {
    expect(hasPlatformPermission(undefined, "platform.usage.view")).toBe(false);
    expect(hasPlatformRole(null, "platform_admin")).toBe(false);
  });

  it("combines permissions for users with multiple tenant roles", () => {
    const context = makeContext(["tutor", "student"]);

    expect(hasTenantRole(context, "tutor")).toBe(true);
    expect(hasTenantRole(context, "student")).toBe(true);
    expect(hasTenantPermission(context, "students.view")).toBe(true);
    expect(hasTenantPermission(context, "student.results.view")).toBe(true);
    expect(hasTenantPermission(context, "tenant.users.manage")).toBe(false);
  });
});
