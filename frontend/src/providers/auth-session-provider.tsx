"use client";

import { useEffect, useRef, type ReactNode } from "react";
import { useQueryClient } from "@tanstack/react-query";

import { useSession } from "@/hooks/auth/use-session";
import { clearPrivateQueries } from "@/lib/auth/session-cache";

/**
 * Restores the session once at application start (a single shared /auth/me
 * query) and clears private caches whenever the authenticated identity
 * changes: sign-out, session loss detected by revalidation, or a different
 * user signing in from another tab.
 */
export function AuthSessionProvider({ children }: { children: ReactNode }) {
  const client = useQueryClient();
  const { status, user } = useSession();
  const previousUserId = useRef<string | null | undefined>(undefined);

  const currentUserId =
    status === "authenticated"
      ? (user?.public_id ?? null)
      : status === "unauthenticated"
        ? null
        : undefined;

  useEffect(() => {
    // Unknown state (loading / error): keep caches, nothing is confirmed.
    if (currentUserId === undefined) {
      return;
    }

    const previous = previousUserId.current;
    previousUserId.current = currentUserId;

    if (previous !== undefined && previous !== null && previous !== currentUserId) {
      void clearPrivateQueries(client);
    }
  }, [client, currentUserId]);

  return children;
}
