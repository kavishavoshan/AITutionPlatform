import { RouteBoundary } from "@/features/auth/components/route-boundary";
import { PlatformModuleGate } from "@/features/tenant-admin/components/module-gate";
import { PlatformTenantDetailPage } from "@/features/tenant-admin/components/platform-tenants-pages";

// Rendered only after client-side authorization in the parent layout, which
// intentionally withholds this segment until access is confirmed.
export const instant = false;

export default function Page() {
  return (
    <RouteBoundary>
      <PlatformModuleGate moduleSlug="tenants">
        <PlatformTenantDetailPage />
      </PlatformModuleGate>
    </RouteBoundary>
  );
}
