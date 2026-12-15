import { describe, expect, it } from "vitest";

import {
  currentUserSchema,
  isValidTenantSlug,
  loginFormSchema,
  tenantContextSchema,
  tenantMembershipListSchema,
} from "@/lib/auth/schemas";
import { apiSuccessResponseSchema } from "@/lib/api/schemas";

import { REQUEST_ID, TENANT_A, successEnvelope } from "../../helpers/auth-fixtures";

const rawUser = {
  public_id: "01KCDSER000000000000000001",
  name: "Nimal Perera",
  email: "nimal@example.com",
  email_verified: false,
  must_change_password: false,
  platform_roles: ["platform_admin"],
  platform_permissions: ["platform.tenants.view", "platform.usage.view"],
  tenants: [TENANT_A],
};

describe("Authentication API schemas", () => {
  it("parses the /auth/me profile inside the standard envelope", () => {
    const parsed = apiSuccessResponseSchema(currentUserSchema).parse(successEnvelope(rawUser));

    expect(parsed.request_id).toBe(REQUEST_ID);
    expect(parsed.data.platform_roles).toEqual(["platform_admin"]);
    expect(parsed.data.tenants[0]?.slug).toBe("alpha-tuition");
  });

  it("drops unknown roles and permissions instead of granting them", () => {
    const parsed = currentUserSchema.parse({
      ...rawUser,
      platform_roles: ["platform_admin", "super_user"],
      platform_permissions: ["platform.tenants.view", "platform.everything", "students.view"],
    });

    expect(parsed.platform_roles).toEqual(["platform_admin"]);
    // Tenant permissions are never accepted as platform permissions.
    expect(parsed.platform_permissions).toEqual(["platform.tenants.view"]);
  });

  it("rejects malformed profiles", () => {
    expect(currentUserSchema.safeParse({ ...rawUser, public_id: "1" }).success).toBe(false);
    expect(currentUserSchema.safeParse({ ...rawUser, tenants: null }).success).toBe(false);
    expect(currentUserSchema.safeParse({ ...rawUser, email_verified: "yes" }).success).toBe(false);
    expect(currentUserSchema.safeParse({ name: "x" }).success).toBe(false);
  });

  it("drops tenant memberships with invalid slugs (fail closed per tenant)", () => {
    expect(tenantMembershipListSchema.parse([TENANT_A])).toEqual([TENANT_A]);
    expect(tenantMembershipListSchema.parse([{ ...TENANT_A, slug: "../admin" }])).toEqual([]);
    expect(tenantMembershipListSchema.safeParse(null).success).toBe(false);
  });

  it("keeps tenant permissions separate from platform permissions", () => {
    const parsed = tenantContextSchema.parse({
      tenant: { public_id: TENANT_A.public_id, name: TENANT_A.name, slug: TENANT_A.slug },
      membership_public_id: TENANT_A.membership_public_id,
      roles: ["tutor", "platform_admin", "janitor"],
      permissions: ["students.view", "platform.tenants.manage", "unknown.permission"],
    });

    expect(parsed.roles).toEqual(["tutor"]);
    expect(parsed.permissions).toEqual(["students.view"]);
  });

  it("validates tenant slugs like the backend middleware", () => {
    expect(isValidTenantSlug("alpha-tuition")).toBe(true);
    expect(isValidTenantSlug("a1")).toBe(true);
    expect(isValidTenantSlug("Alpha")).toBe(false);
    expect(isValidTenantSlug("-alpha")).toBe(false);
    expect(isValidTenantSlug("alpha--tuition")).toBe(false);
    expect(isValidTenantSlug("a".repeat(81))).toBe(false);
    expect(isValidTenantSlug("")).toBe(false);
  });
});

describe("Login form schema", () => {
  it("trims the email address", () => {
    expect(loginFormSchema.parse({ email: "  nimal@example.com ", password: "secret" }).email).toBe(
      "nimal@example.com",
    );
  });

  it("returns translation keys as validation messages", () => {
    const result = loginFormSchema.safeParse({ email: "", password: "" });

    expect(result.success).toBe(false);
    const messages = result.error?.issues.map((issue) => issue.message);
    expect(messages).toContain("auth.validation.emailRequired");
    expect(messages).toContain("auth.validation.passwordRequired");
  });

  it("rejects invalid and overlong values", () => {
    const invalid = loginFormSchema.safeParse({ email: "not-an-email", password: "x" });
    expect(invalid.error?.issues[0]?.message).toBe("auth.validation.emailInvalid");

    const longPassword = loginFormSchema.safeParse({
      email: "a@example.com",
      password: "x".repeat(1025),
    });
    expect(longPassword.error?.issues[0]?.message).toBe("auth.validation.passwordTooLong");

    const longEmail = loginFormSchema.safeParse({
      email: `${"a".repeat(250)}@example.com`,
      password: "x",
    });
    expect(longEmail.error?.issues[0]?.message).toBe("auth.validation.emailTooLong");
  });
});
