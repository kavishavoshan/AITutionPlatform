"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";

import { SKIP_GLOBAL_AUTH_HANDLING } from "@/lib/auth/auth-error-handler";
import { queryKeys } from "@/lib/query-keys";
import { changePassword } from "@/services/auth/auth-service";
import type { ChangePasswordInput } from "@/types/tenant-admin";

/**
 * Changes the signed-in user's password. On success the session is
 * revalidated so a cleared must_change_password flag takes effect.
 * Never retried automatically.
 */
export function useChangePassword() {
  const client = useQueryClient();

  return useMutation<void, Error, ChangePasswordInput>({
    mutationKey: ["auth", "password"],
    mutationFn: (input) => changePassword(input),
    retry: false,
    // Variables contain passwords: drop them from the cache on unmount.
    gcTime: 0,
    meta: { [SKIP_GLOBAL_AUTH_HANDLING]: true },
    onSuccess: async () => {
      await client.invalidateQueries({ queryKey: queryKeys.auth.session(), exact: true });
    },
  });
}
