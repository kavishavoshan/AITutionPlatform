export const queryKeys = {
  system: {
    all: ["system"] as const,
    health: () => ["system", "health"] as const,
  },

  auth: {
    all: ["auth"] as const,
    session: () => ["auth", "session"] as const,
    user: (userId: string) => ["auth", "user", userId] as const,
    tenants: (userId: string) => ["auth", "user", userId, "tenants"] as const,
    tenantContext: (userId: string, tenantSlug: string) =>
      ["auth", "user", userId, "tenant-context", tenantSlug] as const,
  },

  /** Platform administration data, scoped to the signed-in user. */
  platform: {
    tenants: (userId: string, filters: Record<string, unknown> = {}) =>
      ["platform", userId, "tenants", "list", filters] as const,
    tenant: (userId: string, tenantPublicId: string) =>
      ["platform", userId, "tenants", "detail", tenantPublicId] as const,
  },

  tenant: (tenantId: string) => ["tenant", tenantId] as const,

  tenantResource: (tenantId: string, resource: string) => ["tenant", tenantId, resource] as const,

  tenantResourceList: (tenantId: string, resource: string, filters: Record<string, unknown> = {}) =>
    ["tenant", tenantId, resource, "list", filters] as const,

  tenantResourceDetail: (tenantId: string, resource: string, resourceId: string) =>
    ["tenant", tenantId, resource, "detail", resourceId] as const,
};
