import { RouteBoundary } from "@/features/auth/components/route-boundary";
import { MarkingSchemeEditorPage } from "@/features/exams/components/marking-scheme-editor-page";
import { TenantModuleGate } from "@/features/tenant-admin/components/module-gate";

// Rendered only after client-side authorization in the parent layout, which
// intentionally withholds this segment until access is confirmed.
export const instant = false;

export default function Page() {
  return (
    <RouteBoundary>
      <TenantModuleGate moduleSlug="examinations">
        <MarkingSchemeEditorPage />
      </TenantModuleGate>
    </RouteBoundary>
  );
}
