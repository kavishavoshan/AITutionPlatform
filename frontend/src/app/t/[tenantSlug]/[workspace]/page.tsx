import { TenantDashboardPage } from "@/features/workspaces/components/tenant-pages";

// Rendered only after client-side authorization in the parent layout, which
// intentionally withholds this segment until access is confirmed.
export const instant = false;

export default function Page() {
  return <TenantDashboardPage />;
}
