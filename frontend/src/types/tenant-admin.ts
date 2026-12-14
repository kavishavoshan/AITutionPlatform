import type { z } from "zod";

import type {
  changePasswordFormSchema,
  createUserFormSchema,
  createdTenantUserSchema,
  platformTenantDetailSchema,
  platformTenantSchema,
  tenantSettingsSchema,
  tenantUserSchema,
  tutorProfileFormSchema,
  userListFiltersSchema,
} from "@/lib/tenant-admin/schemas";

export type TenantSettings = z.infer<typeof tenantSettingsSchema>;

export type TenantUser = z.infer<typeof tenantUserSchema>;

export type CreatedTenantUser = z.infer<typeof createdTenantUserSchema>;

export type CreateUserFormValues = z.input<typeof createUserFormSchema>;

export type CreateUserInput = z.output<typeof createUserFormSchema>;

export type TutorProfileFormValues = z.input<typeof tutorProfileFormSchema>;

export type TutorProfileInput = z.output<typeof tutorProfileFormSchema>;

export type UserListFilters = z.output<typeof userListFiltersSchema>;

export type PlatformTenant = z.infer<typeof platformTenantSchema>;

export type PlatformTenantDetail = z.infer<typeof platformTenantDetailSchema>;

export type ChangePasswordFormValues = z.input<typeof changePasswordFormSchema>;

export type ChangePasswordInput = z.output<typeof changePasswordFormSchema>;
