import { RouteBoundary } from "@/features/auth/components/route-boundary";
import { StudentSubmissionsPage } from "@/features/submissions/components/student-submissions-page";
import { TenantModuleGate } from "@/features/tenant-admin/components/module-gate";

// Rendered only after client-side authorization in the parent layout, which
// intentionally withholds this segment until access is confirmed.
export const instant = false;

export default function Page() {
  return (
    <RouteBoundary>
      <TenantModuleGate moduleSlug="submissions">
        <StudentSubmissionsPage />
      </TenantModuleGate>
    </RouteBoundary>
  );
}
