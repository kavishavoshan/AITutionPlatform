import type { z } from "zod";

import type {
  currentUserSchema,
  loginFormSchema,
  tenantContextSchema,
  tenantMembershipSchema,
} from "@/lib/auth/schemas";

export type CurrentUser = z.infer<typeof currentUserSchema>;

export type TenantMembership = z.infer<typeof tenantMembershipSchema>;

export type TenantContext = z.infer<typeof tenantContextSchema>;

export type LoginFormValues = z.input<typeof loginFormSchema>;

export type LoginCredentials = z.output<typeof loginFormSchema>;

/** Why the session ended, used for user-facing feedback on the login page. */
export type SessionEndReason = "expired" | "signed_out";

export type SessionState =
  | { status: "authenticated"; user: CurrentUser }
  | { status: "unauthenticated"; reason: SessionEndReason | null };
