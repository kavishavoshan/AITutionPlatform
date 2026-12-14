import type { Metadata } from "next";

import { LoginPage } from "@/features/auth/components/login-page";
import { RouteBoundary } from "@/features/auth/components/route-boundary";

export const metadata: Metadata = {
  title: "Sign in",
  robots: { index: false },
};

export default function Page() {
  return (
    <RouteBoundary>
      <LoginPage />
    </RouteBoundary>
  );
}
