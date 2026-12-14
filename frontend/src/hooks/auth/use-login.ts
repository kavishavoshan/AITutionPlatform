"use client";

import { useMutation, useQueryClient, type QueryClient } from "@tanstack/react-query";

import { API_ERROR_CODES } from "@/constants/api-errors";
import { fetchSessionState } from "@/hooks/auth/use-session";
import { ApiError } from "@/lib/api/api-error";
import { SKIP_GLOBAL_AUTH_HANDLING } from "@/lib/auth/auth-error-handler";
import { setAuthenticatedSession } from "@/lib/auth/session-cache";
import { queryKeys } from "@/lib/query-keys";
import { initializeCsrfProtection, login } from "@/services/auth/auth-service";
import type { CurrentUser, LoginCredentials } from "@/types/auth";

/**
 * The backend answers HTTP 422 both for invalid credentials and for a login
 * attempt while a session is already authenticated. The two are told apart by
 * revalidating the session with /auth/me (not by message text): only a
 * confirmed authenticated session turns the 422 into ALREADY_AUTHENTICATED.
 * If revalidation is inconclusive, the original 422 is reported.
 */
async function classifyLoginRejection(client: QueryClient, error: ApiError): Promise<ApiError> {
  try {
    const state = await client.fetchQuery({
      queryKey: queryKeys.auth.session(),
      queryFn: ({ signal }) => fetchSessionState(client, signal),
      staleTime: 0,
    });

    if (state.status === "authenticated") {
      return new ApiError("A session is already authenticated.", {
        code: API_ERROR_CODES.ALREADY_AUTHENTICATED,
        status: 422,
        requestId: error.requestId,
      });
    }
  } catch {
    // Revalidation failed: keep the backend's 422.
  }

  return error;
}

/**
 * Initialises Sanctum CSRF protection and submits credentials.
 * Never retried automatically.
 */
export function useLogin() {
  const client = useQueryClient();

  return useMutation<CurrentUser, Error, LoginCredentials>({
    mutationKey: ["auth", "login"],
    mutationFn: async (credentials) => {
      await initializeCsrfProtection();

      try {
        return await login(credentials);
      } catch (error) {
        if (error instanceof ApiError && error.status === 422) {
          throw await classifyLoginRejection(client, error);
        }

        throw error;
      }
    },
    retry: false,
    meta: { [SKIP_GLOBAL_AUTH_HANDLING]: true },
    onSuccess: async (user) => {
      await setAuthenticatedSession(client, user);
    },
  });
}
