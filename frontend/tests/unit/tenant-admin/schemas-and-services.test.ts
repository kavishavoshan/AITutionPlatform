import { afterEach, describe, expect, it } from "vitest";

import {
  changePasswordFormSchema,
  createUploadFormSchema,
  createUserFormSchema,
  publicationFormSchema,
  tenantSettingsSchema,
  tenantUserSchema,
} from "@/lib/tenant-admin/schemas";
import { getPlatformTenant, listPlatformTenants } from "@/services/platform/tenants-service";
import { getTenantSettings, updateTenantSettings } from "@/services/tenant/settings-service";
import {
  createTenantUser,
  listTenantUsers,
  setTenantMembershipEnabled,
  setTenantUserRole,
  updateTutorProfile,
} from "@/services/tenant/users-service";
import { changePassword } from "@/services/auth/auth-service";

import { REQUEST_ID, successEnvelope } from "../../helpers/auth-fixtures";
import { mockHttp } from "../../helpers/http-mock";
import { makeSettings, makeTenantUser, pagination } from "../../helpers/tenant-admin-fixtures";

let http: ReturnType<typeof mockHttp> | null = null;

afterEach(() => {
  http?.restore();
  http = null;
});

function paginated<T>(items: T[], total = items.length) {
  return { ...successEnvelope(items), meta: { pagination: pagination(total) } };
}

describe("Tenant admin schemas", () => {
  it("parses tenant settings and rejects malformed values", () => {
    expect(tenantSettingsSchema.parse(makeSettings()).profile.name).toBe("Alpha Tuition");
    expect(
      tenantSettingsSchema.safeParse({
        ...makeSettings(),
        branding: { primary_color: "blue", tagline: null },
      }).success,
    ).toBe(false);
    expect(
      tenantSettingsSchema.safeParse({
        ...makeSettings(),
        upload_limits: { max_file_size_mb: 5, max_pages: 2, allowed_mime_types: ["text/html"] },
      }).success,
    ).toBe(false);
  });

  it("drops unknown roles from tenant users", () => {
    const parsed = tenantUserSchema.parse({
      ...makeTenantUser(),
      roles: ["tutor", "platform_admin", "root"],
    });

    expect(parsed.roles).toEqual(["tutor"]);
  });

  it("only allows tutor and owner roles in the create form", () => {
    const base = { name: "A", email: "a@example.test", contact_phone: "", bio: "" };

    expect(createUserFormSchema.safeParse({ ...base, role: "tutor" }).success).toBe(true);
    expect(createUserFormSchema.safeParse({ ...base, role: "tenant_owner" }).success).toBe(true);
    expect(createUserFormSchema.safeParse({ ...base, role: "student" }).success).toBe(false);
    expect(createUserFormSchema.safeParse({ ...base, role: "platform_admin" }).success).toBe(false);
  });

  it("requires automatic mode for automatic publication", () => {
    expect(
      publicationFormSchema.safeParse({ mode: "manual", automatic_enabled: true }).error?.issues[0]
        ?.message,
    ).toBe("tenantSettings.validation.automaticRequiresMode");
    expect(
      publicationFormSchema.safeParse({ mode: "automatic", automatic_enabled: true }).success,
    ).toBe(true);
  });

  it("bounds upload limits by the platform maximums", () => {
    const schema = createUploadFormSchema({ max_file_size_mb: 10, max_pages: 10 });
    const valid = { max_file_size_mb: 5, max_pages: 3, allowed_mime_types: ["application/pdf"] };

    expect(schema.safeParse(valid).success).toBe(true);
    expect(schema.safeParse({ ...valid, max_file_size_mb: 11 }).success).toBe(false);
    expect(schema.safeParse({ ...valid, max_pages: 0 }).success).toBe(false);
    expect(schema.safeParse({ ...valid, max_pages: Number.NaN }).success).toBe(false);
    expect(schema.safeParse({ ...valid, allowed_mime_types: [] }).success).toBe(false);
  });

  it("enforces the password policy in the change password form", () => {
    const base = { current_password: "OldPassword123" };
    const check = (password: string, confirmation = password) =>
      changePasswordFormSchema.safeParse({ ...base, password, password_confirmation: confirmation })
        .success;

    expect(check("NewPassword4567")).toBe(true);
    expect(check("short1A")).toBe(false);
    expect(check("alllowercase123")).toBe(false);
    expect(check("NoNumbersHereAtAll")).toBe(false);
    expect(check("OldPassword123")).toBe(false);
    expect(check("NewPassword4567", "Different4567A")).toBe(false);
  });
});

describe("Tenant admin services", () => {
  it("loads and patches settings for the tenant in the URL", async () => {
    http = mockHttp(() => ({ status: 200, data: successEnvelope(makeSettings()) }));

    await getTenantSettings("alpha-tuition");
    await updateTenantSettings("alpha-tuition", { branding: { tagline: "Hi" } });

    expect(http.requests.map((r) => `${r.method} ${r.url}`)).toEqual([
      "GET http://localhost:8000/api/v1/tenants/alpha-tuition/settings",
      "PATCH http://localhost:8000/api/v1/tenants/alpha-tuition/settings",
    ]);
    expect(JSON.parse(String(http.requests[1]?.config.data))).toEqual({
      branding: { tagline: "Hi" },
    });
  });

  it("lists users with filters and validated pagination", async () => {
    http = mockHttp(() => ({ status: 200, data: paginated([makeTenantUser()], 41) }));

    const page = await listTenantUsers(
      "alpha-tuition",
      { search: "  nimal ", role: "tutor", status: "all", page: 3 },
      20,
    );

    expect(page.pagination.total).toBe(41);
    expect(http.requests[0]?.config.params).toEqual({
      page: 3,
      per_page: 20,
      search: "nimal",
      role: "tutor",
    });
  });

  it("rejects list responses without valid pagination metadata", async () => {
    http = mockHttp(() => ({ status: 200, data: successEnvelope([makeTenantUser()]) }));

    const error = await listTenantUsers(
      "alpha-tuition",
      { search: "", role: "all", status: "all", page: 1 },
      20,
    ).catch((e) => e);

    expect(error.code).toBe("INVALID_RESPONSE");
    expect(error.requestId).toBe(REQUEST_ID);
  });

  it("creates accounts without sending passwords or tenant identifiers", async () => {
    http = mockHttp(() => ({
      status: 201,
      data: successEnvelope({ user: makeTenantUser(), temporary_password: "Temp0raryPassw0rd" }),
    }));

    const created = await createTenantUser("alpha-tuition", {
      name: "Nimal",
      email: "nimal@example.test",
      role: "tutor",
      contact_phone: "",
      bio: "",
    });

    expect(created.temporary_password).toBe("Temp0raryPassw0rd");
    expect(JSON.parse(String(http.requests[0]?.config.data))).toEqual({
      name: "Nimal",
      email: "nimal@example.test",
      role: "tutor",
      contact_phone: null,
      bio: null,
    });
  });

  it("uses the documented endpoints for profile, roles and membership", async () => {
    const user = makeTenantUser();
    http = mockHttp(() => ({ status: 200, data: successEnvelope(user) }));
    const id = user.membership_public_id;

    await updateTutorProfile("alpha-tuition", id, {
      display_name: "N",
      contact_phone: "",
      bio: "",
    });
    await setTenantUserRole("alpha-tuition", id, "tenant_owner", true);
    await setTenantUserRole("alpha-tuition", id, "tenant_owner", false);
    await setTenantMembershipEnabled("alpha-tuition", id, false, "  Left  ");
    await setTenantMembershipEnabled("alpha-tuition", id, true);

    const base = `http://localhost:8000/api/v1/tenants/alpha-tuition/users/${id}`;
    expect(http.requests.map((r) => `${r.method} ${r.url}`)).toEqual([
      `PATCH ${base}/profile`,
      `PUT ${base}/roles/tenant_owner`,
      `DELETE ${base}/roles/tenant_owner`,
      `POST ${base}/disable`,
      `POST ${base}/enable`,
    ]);
    expect(JSON.parse(String(http.requests[3]?.config.data))).toEqual({ reason: "Left" });
  });

  it("calls the platform tenant endpoints", async () => {
    http = mockHttp((config) =>
      config.url === "/platform/tenants"
        ? {
            status: 200,
            data: paginated([
              {
                public_id: "01KCTENANTA000000000000000",
                name: "Alpha",
                slug: "alpha",
                status: "active",
                timezone: "Asia/Colombo",
                activated_at: null,
                created_at: "2026-12-01T00:00:00+00:00",
                active_member_count: 3,
              },
            ]),
          }
        : { status: 404, data: null },
    );

    const list = await listPlatformTenants({ search: "", status: "suspended", page: 1 }, 20);
    expect(list.tenants[0]?.active_member_count).toBe(3);
    expect(http.requests[0]?.config.params).toEqual({ page: 1, per_page: 20, status: "suspended" });

    await expect(getPlatformTenant("01KCTENANTA000000000000000")).rejects.toMatchObject({
      status: 404,
    });
  });

  it("changes the password through PUT /auth/password", async () => {
    http = mockHttp(() => ({ status: 200, data: successEnvelope(null) }));

    await changePassword({
      current_password: "a",
      password: "NewPassword4567",
      password_confirmation: "NewPassword4567",
    });

    expect(http.requests[0]?.method).toBe("PUT");
    expect(http.requests[0]?.url).toBe("http://localhost:8000/api/v1/auth/password");
  });
});
