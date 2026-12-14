import { z } from "zod";

import { publicIdSchema, tenantSlugSchema } from "@/lib/auth/schemas";
import { isTenantRole } from "@/lib/auth/permissions";

const isoDateTime = z.iso.datetime({ offset: true });

/* ------------------------------------------------------------------ */
/* AIT-019 tenant settings                                             */
/* ------------------------------------------------------------------ */

export const SUPPORTED_UPLOAD_MIME_TYPES = [
  "application/pdf",
  "image/jpeg",
  "image/png",
  "image/webp",
] as const;

export type UploadMimeType = (typeof SUPPORTED_UPLOAD_MIME_TYPES)[number];

const uploadMimeTypeSchema = z.enum(SUPPORTED_UPLOAD_MIME_TYPES);

const uploadLimitsSchema = z.object({
  max_file_size_mb: z.number().int().min(1),
  max_pages: z.number().int().min(1),
  allowed_mime_types: z.array(uploadMimeTypeSchema),
});

export const tenantSettingsSchema = z.object({
  tenant: z.object({
    public_id: publicIdSchema,
    slug: tenantSlugSchema,
    status: z.enum(["active", "suspended", "closed"]),
    activated_at: isoDateTime.nullable(),
    created_at: isoDateTime.nullable(),
  }),
  profile: z.object({
    name: z.string().min(1),
    description: z.string().nullable(),
    contact_email: z.string().nullable(),
    contact_phone: z.string().nullable(),
  }),
  preferences: z.object({
    timezone: z.string().min(1),
    locale: z.enum(["en", "si"]),
  }),
  branding: z.object({
    primary_color: z
      .string()
      .regex(/^#[0-9a-f]{6}$/)
      .nullable(),
    tagline: z.string().nullable(),
  }),
  publication: z.object({
    mode: z.enum(["manual", "automatic"]),
    automatic_enabled: z.boolean(),
  }),
  upload_limits: uploadLimitsSchema,
  platform_limits: uploadLimitsSchema,
});

/** Partial update payload: one or more sections (PATCH semantics). */
export interface TenantSettingsUpdate {
  profile?: {
    name?: string;
    description?: string | null;
    contact_email?: string | null;
    contact_phone?: string | null;
  };
  preferences?: { timezone?: string; locale?: "en" | "si" };
  branding?: { primary_color?: string | null; tagline?: string | null };
  publication?: { mode?: "manual" | "automatic"; automatic_enabled?: boolean };
  upload_limits?: {
    max_file_size_mb?: number;
    max_pages?: number;
    allowed_mime_types?: UploadMimeType[];
  };
}

const PHONE_PATTERN = /^\+?[0-9][0-9 ()-]{5,29}$/;

const optionalText = (max: number, message: string) => z.string().trim().max(max, message);

export const profileFormSchema = z.object({
  name: z
    .string()
    .trim()
    .min(1, "tenantSettings.validation.nameRequired")
    .max(150, "tenantSettings.validation.nameTooLong"),
  description: optionalText(1000, "tenantSettings.validation.descriptionTooLong"),
  contact_email: z
    .string()
    .trim()
    .max(254, "tenantSettings.validation.emailInvalid")
    .refine((value) => value === "" || z.email().safeParse(value).success, {
      message: "tenantSettings.validation.emailInvalid",
    }),
  contact_phone: z
    .string()
    .trim()
    .refine((value) => value === "" || PHONE_PATTERN.test(value), {
      message: "tenantSettings.validation.phoneInvalid",
    }),
});

export const brandingFormSchema = z.object({
  primary_color: z
    .string()
    .trim()
    .refine((value) => value === "" || /^#[0-9a-fA-F]{6}$/.test(value), {
      message: "tenantSettings.validation.colorInvalid",
    }),
  tagline: optionalText(150, "tenantSettings.validation.taglineTooLong"),
});

export const preferencesFormSchema = z.object({
  timezone: z.string().min(1, "tenantSettings.validation.timezoneRequired"),
  locale: z.enum(["en", "si"]),
});

export const publicationFormSchema = z
  .object({
    mode: z.enum(["manual", "automatic"]),
    automatic_enabled: z.boolean(),
  })
  .refine((value) => value.mode === "automatic" || !value.automatic_enabled, {
    message: "tenantSettings.validation.automaticRequiresMode",
    path: ["automatic_enabled"],
  });

export function createUploadFormSchema(limits: { max_file_size_mb: number; max_pages: number }) {
  return z.object({
    max_file_size_mb: z
      .number({ error: "tenantSettings.validation.uploadSizeRange" })
      .int("tenantSettings.validation.wholeNumber")
      .min(1, "tenantSettings.validation.uploadSizeRange")
      .max(limits.max_file_size_mb, "tenantSettings.validation.uploadSizeRange"),
    max_pages: z
      .number({ error: "tenantSettings.validation.pagesRange" })
      .int("tenantSettings.validation.wholeNumber")
      .min(1, "tenantSettings.validation.pagesRange")
      .max(limits.max_pages, "tenantSettings.validation.pagesRange"),
    allowed_mime_types: z
      .array(uploadMimeTypeSchema)
      .min(1, "tenantSettings.validation.mimeTypesRequired"),
  });
}

/* ------------------------------------------------------------------ */
/* AIT-020 tenant users                                                */
/* ------------------------------------------------------------------ */

export const MANAGEABLE_TENANT_ROLES = ["tenant_owner", "tutor"] as const;

export type ManageableTenantRole = (typeof MANAGEABLE_TENANT_ROLES)[number];

export function isManageableTenantRole(value: unknown): value is ManageableTenantRole {
  return value === "tenant_owner" || value === "tutor";
}

export const tenantUserSchema = z.object({
  membership_public_id: publicIdSchema,
  user_public_id: publicIdSchema,
  name: z.string().min(1),
  email: z.string().min(1),
  membership_status: z.enum(["active", "disabled"]),
  account_status: z.enum(["active", "disabled"]),
  // Unknown roles are dropped; they never grant anything in the UI.
  roles: z.array(z.string()).transform((roles) => roles.filter(isTenantRole)),
  password_change_pending: z.boolean(),
  is_current_user: z.boolean(),
  joined_at: isoDateTime.nullable(),
  disabled_at: isoDateTime.nullable(),
  tutor_profile: z
    .object({
      display_name: z.string(),
      contact_phone: z.string().nullable(),
      bio: z.string().nullable(),
    })
    .nullable(),
});

export const createdTenantUserSchema = z.object({
  user: tenantUserSchema,
  temporary_password: z.string().min(12),
});

export const createUserFormSchema = z.object({
  name: z
    .string()
    .trim()
    .min(1, "tenantUsers.validation.nameRequired")
    .max(150, "tenantUsers.validation.nameTooLong"),
  email: z
    .string()
    .trim()
    .min(1, "tenantUsers.validation.emailRequired")
    .max(254, "tenantUsers.validation.emailInvalid")
    .pipe(z.email("tenantUsers.validation.emailInvalid")),
  role: z.enum(MANAGEABLE_TENANT_ROLES),
  contact_phone: z
    .string()
    .trim()
    .refine((value) => value === "" || PHONE_PATTERN.test(value), {
      message: "tenantUsers.validation.phoneInvalid",
    }),
  bio: z.string().trim().max(1000, "tenantUsers.validation.bioTooLong"),
});

export const tutorProfileFormSchema = z.object({
  display_name: z
    .string()
    .trim()
    .min(1, "tenantUsers.validation.nameRequired")
    .max(150, "tenantUsers.validation.nameTooLong"),
  contact_phone: z
    .string()
    .trim()
    .refine((value) => value === "" || PHONE_PATTERN.test(value), {
      message: "tenantUsers.validation.phoneInvalid",
    }),
  bio: z.string().trim().max(1000, "tenantUsers.validation.bioTooLong"),
});

export const userListFiltersSchema = z.object({
  search: z.string().max(100).default(""),
  role: z.enum(["all", "tenant_owner", "tutor", "student"]).default("all"),
  status: z.enum(["all", "active", "disabled"]).default("all"),
  page: z.number().int().min(1).default(1),
});

/* ------------------------------------------------------------------ */
/* Platform tenants (read-only)                                         */
/* ------------------------------------------------------------------ */

export const platformTenantSchema = z.object({
  public_id: publicIdSchema,
  name: z.string().min(1),
  slug: tenantSlugSchema,
  status: z.enum(["active", "suspended", "closed"]),
  timezone: z.string(),
  activated_at: isoDateTime.nullable(),
  created_at: isoDateTime,
  active_member_count: z.number().int().min(0),
});

export const platformTenantDetailSchema = platformTenantSchema.extend({
  settings: z.object({
    locale: z.string().nullable(),
    publication_mode: z.string().nullable(),
    automatic_publication_enabled: z.boolean(),
  }),
  active_role_counts: z.object({
    tenant_owner: z.number().int().min(0),
    tutor: z.number().int().min(0),
    student: z.number().int().min(0),
  }),
});

/* ------------------------------------------------------------------ */
/* Password change                                                      */
/* ------------------------------------------------------------------ */

export const changePasswordFormSchema = z
  .object({
    current_password: z.string().min(1, "password.validation.currentRequired").max(1024),
    password: z
      .string()
      .min(12, "password.validation.policy")
      .max(1024, "password.validation.policy")
      .refine((value) => /[a-z]/.test(value) && /[A-Z]/.test(value) && /[0-9]/.test(value), {
        message: "password.validation.policy",
      }),
    password_confirmation: z.string(),
  })
  .refine((value) => value.password === value.password_confirmation, {
    message: "password.validation.mismatch",
    path: ["password_confirmation"],
  })
  .refine((value) => value.password !== value.current_password, {
    message: "password.validation.sameAsCurrent",
    path: ["password"],
  });
