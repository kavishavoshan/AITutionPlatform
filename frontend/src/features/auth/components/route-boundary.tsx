import { Suspense, type ReactNode } from "react";

import { FullPageState } from "@/features/auth/components/auth-states";
import { LoadingState } from "@/components/common/states";

/**
 * Suspense boundary for client-rendered authenticated routes. Route params and
 * search params are request-time data, and session-dependent content is only
 * rendered in the browser, so the prerendered shell is just this fallback.
 */
export function RouteBoundary({ children }: { children: ReactNode }) {
  return (
    <Suspense
      fallback={
        <FullPageState>
          <LoadingState />
        </FullPageState>
      }
    >
      {children}
    </Suspense>
  );
}
