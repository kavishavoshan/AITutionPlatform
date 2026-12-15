import { RouteBoundary } from "@/features/auth/components/route-boundary";
import { TenantModuleGate } from "@/features/tenant-admin/components/module-gate";
import { TenantUsersPage } from "@/features/tenant-admin/components/tenant-users-page";

// Rendered only after client-side authorization in the parent layout, which
// intentionally withholds this segment until access is confirmed.
export const instant = false;

export default function Page() {
  return (
    <RouteBoundary>
      <TenantModuleGate moduleSlug="tutors">
        <TenantUsersPage />
      </TenantModuleGate>
    </RouteBoundary>
  );
}
