import { API_ERROR_CODES } from "@/constants/api-errors";
import { ApiError } from "@/lib/api/api-error";
import { apiClient, backendClient } from "@/lib/api-client";
import { parseApiResponse } from "@/lib/api/parse-response";
import {
  currentUserSchema,
  isValidTenantSlug,
  logoutDataSchema,
  tenantContextSchema,
  tenantMembershipListSchema,
} from "@/lib/auth/schemas";
import type { CurrentUser, LoginCredentials, TenantContext, TenantMembership } from "@/types/auth";

export const CSRF_COOKIE_PATH = "/sanctum/csrf-cookie";

/**
 * Requests the Sanctum XSRF-TOKEN cookie from the Laravel application root
 * (not the /api/v1 base path). Must run before login.
 */
export async function initializeCsrfProtection(): Promise<void> {
  await backendClient.get(CSRF_COOKIE_PATH);
}

export async function login(credentials: LoginCredentials): Promise<CurrentUser> {
  const response = await apiClient.post<unknown>("/auth/login", {
    email: credentials.email,
    password: credentials.password,
  });

  return parseApiResponse(response.data, currentUserSchema).data;
}

export async function logout(): Promise<void> {
  const response = await apiClient.post<unknown>("/auth/logout");

  parseApiResponse(response.data, logoutDataSchema);
}

export async function getCurrentUser(signal?: AbortSignal): Promise<CurrentUser> {
  const response = await apiClient.get<unknown>("/auth/me", { signal });

  return parseApiResponse(response.data, currentUserSchema).data;
}

export async function getAvailableTenants(signal?: AbortSignal): Promise<TenantMembership[]> {
  const response = await apiClient.get<unknown>("/auth/tenants", { signal });

  return parseApiResponse(response.data, tenantMembershipListSchema).data;
}

export async function getTenantContext(
  tenantSlug: string,
  signal?: AbortSignal,
): Promise<TenantContext> {
  // The backend rejects malformed slugs with 404; fail closed without a request.
  if (!isValidTenantSlug(tenantSlug)) {
    throw new ApiError("Resource not found.", {
      code: API_ERROR_CODES.NOT_FOUND,
      status: 404,
    });
  }

  const response = await apiClient.get<unknown>(
    `/tenants/${encodeURIComponent(tenantSlug)}/auth/context`,
    { signal },
  );

  const parsed = parseApiResponse(response.data, tenantContextSchema);

  // A context for a different tenant than requested must never be used.
  if (parsed.data.tenant.slug !== tenantSlug) {
    throw new ApiError("The server returned an invalid response.", {
      code: API_ERROR_CODES.INVALID_RESPONSE,
      requestId: parsed.request_id,
    });
  }

  return parsed.data;
}

export interface ChangePasswordPayload {
  current_password: string;
  password: string;
  password_confirmation: string;
}

/** Changes the signed-in user's password (also clears a pending forced change). */
export async function changePassword(payload: ChangePasswordPayload): Promise<void> {
  const response = await apiClient.put<unknown>("/auth/password", payload);

  parseApiResponse(response.data, logoutDataSchema);
}
