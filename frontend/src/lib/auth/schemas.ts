import { z } from "zod";

import {
  isPlatformPermission,
  isPlatformRole,
  isTenantPermission,
  isTenantRole,
} from "@/lib/auth/permissions";

/** Laravel ULID public identifier (Crockford base32, uppercase). */
export const publicIdSchema = z.string().regex(/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/i);

/** Mirrors ResolveTenantMiddleware slug validation. */
export const TENANT_SLUG_PATTERN = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;

export const tenantSlugSchema = z.string().min(1).max(80).regex(TENANT_SLUG_PATTERN);

export function isValidTenantSlug(value: unknown): value is string {
  return tenantSlugSchema.safeParse(value).success;
}

/*
 * Roles and permissions are parsed as strings and reduced to the known
 * catalog. Unknown values are dropped so they can never grant access, while a
 * newly introduced backend value does not break session restoration.
 */
const platformRolesSchema = z
  .array(z.string())
  .transform((values) => values.filter(isPlatformRole));

const platformPermissionsSchema = z
  .array(z.string())
  .transform((values) => values.filter(isPlatformPermission));

const tenantRolesSchema = z.array(z.string()).transform((values) => values.filter(isTenantRole));

const tenantPermissionsSchema = z
  .array(z.string())
  .transform((values) => values.filter(isTenantPermission));

export const tenantMembershipSchema = z.object({
  public_id: publicIdSchema,
  name: z.string().min(1),
  slug: tenantSlugSchema,
  membership_public_id: publicIdSchema,
});

/**
 * Malformed membership entries are dropped (fail closed for that tenant)
 * instead of invalidating the whole profile and blocking every workspace.
 */
export const tenantMembershipListSchema = z.array(z.unknown()).transform((entries) =>
  entries.flatMap((entry) => {
    const parsed = tenantMembershipSchema.safeParse(entry);

    return parsed.success ? [parsed.data] : [];
  }),
);

export const currentUserSchema = z.object({
  public_id: publicIdSchema,
  name: z.string().min(1),
  email: z.string().min(1),
  email_verified: z.boolean(),
  /** Set for administrator-created accounts until the temporary password is replaced. */
  must_change_password: z.boolean(),
  platform_roles: platformRolesSchema,
  platform_permissions: platformPermissionsSchema,
  tenants: tenantMembershipListSchema,
});

export const tenantContextSchema = z.object({
  tenant: z.object({
    public_id: publicIdSchema,
    name: z.string().min(1),
    slug: tenantSlugSchema,
  }),
  membership_public_id: publicIdSchema,
  roles: tenantRolesSchema,
  permissions: tenantPermissionsSchema,
});

export const logoutDataSchema = z.null();

/*
 * Login form validation mirrors LoginRequest rules. Messages are translation
 * keys resolved at render time so validation errors follow the active locale.
 */
export const loginFormSchema = z.object({
  email: z
    .string()
    .trim()
    .min(1, "auth.validation.emailRequired")
    .max(254, "auth.validation.emailTooLong")
    .pipe(z.email("auth.validation.emailInvalid")),
  password: z
    .string()
    .min(1, "auth.validation.passwordRequired")
    .max(1024, "auth.validation.passwordTooLong"),
});
