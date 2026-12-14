import { PlatformDashboardPage } from "@/features/workspaces/components/platform-pages";

// Rendered only after client-side authorization in the parent layout, which
// intentionally withholds this segment until access is confirmed.
export const instant = false;

export default function Page() {
  return <PlatformDashboardPage />;
}
