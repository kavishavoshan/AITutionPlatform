import type { Metadata } from "next";

import { RequireAuth } from "@/features/auth/components/require-auth";
import { RouteBoundary } from "@/features/auth/components/route-boundary";
import { WorkspaceSelectionPage } from "@/features/workspaces/components/workspace-selection-page";

export const metadata: Metadata = {
  title: "Workspaces",
  robots: { index: false },
};

export default function Page() {
  return (
    <RouteBoundary>
      <RequireAuth>
        <WorkspaceSelectionPage />
      </RequireAuth>
    </RouteBoundary>
  );
}
