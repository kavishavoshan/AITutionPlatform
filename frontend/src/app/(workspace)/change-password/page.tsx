import type { Metadata } from "next";

import { ChangePasswordPage } from "@/features/auth/components/change-password-page";
import { RequireAuth } from "@/features/auth/components/require-auth";
import { RouteBoundary } from "@/features/auth/components/route-boundary";

export const metadata: Metadata = {
  title: "Change password",
  robots: { index: false },
};

export default function Page() {
  return (
    <RouteBoundary>
      <RequireAuth>
        <ChangePasswordPage />
      </RequireAuth>
    </RouteBoundary>
  );
}
