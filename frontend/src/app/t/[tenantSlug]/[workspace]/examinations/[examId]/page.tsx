import { RouteBoundary } from "@/features/auth/components/route-boundary";
import { ExamDetailRoute } from "@/features/submissions/components/exam-detail-route";
import { TenantModuleGate } from "@/features/tenant-admin/components/module-gate";

// Rendered only after client-side authorization in the parent layout, which
// intentionally withholds this segment until access is confirmed.
export const instant = false;

export default function Page() {
  return (
    <RouteBoundary>
      <TenantModuleGate moduleSlug="examinations">
        <ExamDetailRoute />
      </TenantModuleGate>
    </RouteBoundary>
  );
}
