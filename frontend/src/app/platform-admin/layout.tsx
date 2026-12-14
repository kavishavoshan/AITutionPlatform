import type { Metadata } from "next";

import { RouteBoundary } from "@/features/auth/components/route-boundary";
import { PlatformLayout } from "@/features/workspaces/components/platform-pages";

export const metadata: Metadata = {
  title: "Platform administration",
  robots: { index: false },
};

export default function Layout({ children }: LayoutProps<"/platform-admin">) {
  return (
    <RouteBoundary>
      <PlatformLayout>{children}</PlatformLayout>
    </RouteBoundary>
  );
}
