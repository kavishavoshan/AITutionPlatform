"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";

import { ApiError } from "@/lib/api/api-error";
import { SKIP_GLOBAL_AUTH_HANDLING } from "@/lib/auth/auth-error-handler";
import { endSession } from "@/lib/auth/session-cache";
import { queryKeys } from "@/lib/query-keys";
import { logout } from "@/services/auth/auth-service";

/**
 * Calls the backend logout endpoint. Local authentication state is cleared
 * only when the backend confirms logout, or confirms the session is already
 * unauthenticated (HTTP 401). Any other failure leaves the user signed in and
 * is reported to the caller; it is never retried or replayed.
 */
export function useLogout() {
  const client = useQueryClient();

  return useMutation<void, Error, void>({
    mutationKey: ["auth", "logout"],
    mutationFn: async () => {
      try {
        await logout();
      } catch (error) {
        if (error instanceof ApiError && error.status === 401) {
          return;
        }

        throw error;
      }
    },
    retry: false,
    meta: { [SKIP_GLOBAL_AUTH_HANDLING]: true },
    onSuccess: async () => {
      await endSession(client, "signed_out");
    },
    onError: (error) => {
      // CSRF/session state is uncertain after 419: revalidate, never replay.
      if (error instanceof ApiError && error.status === 419) {
        void client.invalidateQueries({ queryKey: queryKeys.auth.session(), exact: true });
      }
    },
  });
}
