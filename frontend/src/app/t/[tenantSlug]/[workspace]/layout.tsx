import { RouteBoundary } from "@/features/auth/components/route-boundary";
import { TenantWorkspaceLayout } from "@/features/workspaces/components/tenant-workspace-layout";

// Rendered only after client-side authorization in the parent layout, which
// intentionally withholds this segment until access is confirmed.
export const instant = false;

export default function Layout({ children }: LayoutProps<"/t/[tenantSlug]/[workspace]">) {
  return (
    <RouteBoundary>
      <TenantWorkspaceLayout>{children}</TenantWorkspaceLayout>
    </RouteBoundary>
  );
}
