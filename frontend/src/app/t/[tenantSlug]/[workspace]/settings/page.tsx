import { RouteBoundary } from "@/features/auth/components/route-boundary";
import { TenantModuleGate } from "@/features/tenant-admin/components/module-gate";
import { TenantSettingsPage } from "@/features/tenant-admin/components/tenant-settings-page";

// Rendered only after client-side authorization in the parent layout, which
// intentionally withholds this segment until access is confirmed.
export const instant = false;

export default function Page() {
  return (
    <RouteBoundary>
      <TenantModuleGate moduleSlug="settings">
        <TenantSettingsPage />
      </TenantModuleGate>
    </RouteBoundary>
  );
}
