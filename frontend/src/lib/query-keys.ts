export const queryKeys = {
  system: {
    all: ["system"] as const,
    health: () => ["system", "health"] as const,
  },

  tenant: (tenantId: string) => ["tenant", tenantId] as const,

  tenantResource: (tenantId: string, resource: string) => ["tenant", tenantId, resource] as const,

  tenantResourceList: (tenantId: string, resource: string, filters: Record<string, unknown> = {}) =>
    ["tenant", tenantId, resource, "list", filters] as const,

  tenantResourceDetail: (tenantId: string, resource: string, resourceId: string) =>
    ["tenant", tenantId, resource, "detail", resourceId] as const,
};
