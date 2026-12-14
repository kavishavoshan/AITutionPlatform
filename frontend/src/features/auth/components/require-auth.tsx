"use client";

import type { ReactNode } from "react";

import {
  AuthErrorState,
  AuthLoadingState,
  FullPageState,
} from "@/features/auth/components/auth-states";
import { useCurrentLocation } from "@/hooks/auth/use-current-location";
import { useRedirect } from "@/hooks/auth/use-redirect";
import { useSession } from "@/hooks/auth/use-session";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { buildLoginPath } from "@/lib/auth/redirects";
import { useLocale } from "@/providers/locale-provider";

/**
 * Client-side authentication boundary (a UX control; the backend enforces
 * authentication on every protected request). Protected content is never
 * rendered until the session has been confirmed by /auth/me.
 */
export function RequireAuth({ children }: { children: ReactNode }) {
  const { t } = useLocale();
  const session = useSession();
  const location = useCurrentLocation();

  const loginTarget =
    session.status === "unauthenticated"
      ? buildLoginPath(
          session.endReason === "signed_out"
            ? { reason: "signed_out" }
            : { returnTo: location, reason: session.endReason },
        )
      : null;

  useRedirect(loginTarget);

  if (session.status === "authenticated") {
    return children;
  }

  if (session.status === "error") {
    return (
      <FullPageState>
        <AuthErrorState
          message={getLoadErrorMessage(session.error)}
          onRetry={() => void session.refresh()}
        />
      </FullPageState>
    );
  }

  return (
    <FullPageState>
      <AuthLoadingState
        message={session.status === "unauthenticated" ? t("auth.state.redirecting") : undefined}
      />
    </FullPageState>
  );
}
