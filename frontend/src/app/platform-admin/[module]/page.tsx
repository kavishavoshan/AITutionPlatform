import { RouteBoundary } from "@/features/auth/components/route-boundary";
import { PlatformModulePage } from "@/features/workspaces/components/platform-pages";

// Rendered only after client-side authorization in the parent layout, which
// intentionally withholds this segment until access is confirmed.
export const instant = false;

export default function Page() {
  return (
    <RouteBoundary>
      <PlatformModulePage />
    </RouteBoundary>
  );
}
