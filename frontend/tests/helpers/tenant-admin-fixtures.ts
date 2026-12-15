import type { TenantSettings, TenantUser } from "@/types/tenant-admin";

import { TENANT_A } from "./auth-fixtures";

export function makeSettings(overrides: Partial<TenantSettings> = {}): TenantSettings {
  return {
    tenant: {
      public_id: TENANT_A.public_id,
      slug: TENANT_A.slug,
      status: "active",
      activated_at: "2026-12-01T00:00:00+00:00",
      created_at: "2026-12-01T00:00:00+00:00",
    },
    profile: {
      name: "Alpha Tuition",
      description: null,
      contact_email: null,
      contact_phone: null,
    },
    preferences: { timezone: "Asia/Colombo", locale: "en" },
    branding: { primary_color: null, tagline: null },
    publication: { mode: "manual", automatic_enabled: false },
    upload_limits: {
      max_file_size_mb: 10,
      max_pages: 10,
      allowed_mime_types: ["application/pdf", "image/jpeg", "image/png", "image/webp"],
    },
    platform_limits: {
      max_file_size_mb: 10,
      max_pages: 10,
      allowed_mime_types: ["application/pdf", "image/jpeg", "image/png", "image/webp"],
    },
    ...overrides,
  };
}

let sequence = 0;

export function makeTenantUser(overrides: Partial<TenantUser> = {}): TenantUser {
  sequence += 1;
  const suffix = String(sequence).padStart(2, "0");

  return {
    membership_public_id: `01KCMEMBERX0000000000000${suffix}`,
    user_public_id: `01KCDSERX00000000000000${suffix}A`,
    name: `Tutor ${suffix}`,
    email: `tutor${suffix}@example.test`,
    membership_status: "active",
    account_status: "active",
    roles: ["tutor"],
    password_change_pending: false,
    is_current_user: false,
    joined_at: "2026-12-01T00:00:00+00:00",
    disabled_at: null,
    tutor_profile: { display_name: `Tutor ${suffix}`, contact_phone: null, bio: null },
    ...overrides,
  };
}

export function pagination(total: number, page = 1, perPage = 20) {
  const lastPage = Math.max(1, Math.ceil(total / perPage));
  const from = total === 0 ? null : (page - 1) * perPage + 1;
  const to = total === 0 ? null : Math.min(page * perPage, total);

  return {
    current_page: page,
    per_page: perPage,
    total,
    last_page: lastPage,
    from,
    to,
    has_more_pages: page < lastPage,
  };
}
