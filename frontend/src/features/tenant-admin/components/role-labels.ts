import type { TenantRole } from "@/lib/auth/permissions";
import type { TranslationKey } from "@/lib/i18n/messages/en";

export const ROLE_LABELS: Record<TenantRole, TranslationKey> = {
  tenant_owner: "tenantUsers.roles.tenant_owner",
  tutor: "tenantUsers.roles.tutor",
  student: "tenantUsers.roles.student",
};
