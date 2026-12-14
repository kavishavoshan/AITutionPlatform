import type { Metadata } from "next";

import { RouteBoundary } from "@/features/auth/components/route-boundary";
import { TenantLayout } from "@/features/workspaces/components/tenant-layout";

export const metadata: Metadata = {
  robots: { index: false },
};

export default function Layout({ children }: LayoutProps<"/t/[tenantSlug]">) {
  return (
    <RouteBoundary>
      <TenantLayout>{children}</TenantLayout>
    </RouteBoundary>
  );
}
