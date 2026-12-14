import axios, { type AxiosInstance, type InternalAxiosRequestConfig } from "axios";

import { appConfig } from "@/config/app";
import { normalizeApiError } from "@/lib/api/api-error";
import { getSessionGeneration, recordErrorGeneration } from "@/lib/auth/session-generation";

export const XSRF_COOKIE_NAME = "XSRF-TOKEN";
export const XSRF_HEADER_NAME = "X-XSRF-TOKEN";

/**
 * Laravel Sanctum first-party session authentication:
 * - withCredentials sends the HttpOnly session cookie cross-origin.
 * - withXSRFToken lets Axios copy the readable XSRF-TOKEN cookie into the
 *   X-XSRF-TOKEN header for cross-origin requests (frontend and API run on
 *   different ports locally).
 * No bearer tokens are used and nothing is persisted in browser storage.
 */
function createHttpClient(baseURL: string): AxiosInstance {
  const client = axios.create({
    baseURL,
    timeout: 30000,
    withCredentials: true,
    withXSRFToken: true,
    xsrfCookieName: XSRF_COOKIE_NAME,
    xsrfHeaderName: XSRF_HEADER_NAME,
    headers: {
      Accept: "application/json",
      "X-Requested-With": "XMLHttpRequest",
    },
  });

  // Remember which session generation each request started in.
  const requestGenerations = new WeakMap<InternalAxiosRequestConfig, number>();

  client.interceptors.request.use((config) => {
    requestGenerations.set(config, getSessionGeneration());
    return config;
  });

  client.interceptors.response.use(
    (response) => response,
    (error: unknown) => {
      const normalized = normalizeApiError(error);
      const config = axios.isAxiosError(error) ? error.config : undefined;
      const requestGeneration = config ? requestGenerations.get(config) : undefined;

      if (requestGeneration !== undefined) {
        recordErrorGeneration(normalized, requestGeneration);
      }

      return Promise.reject(normalized);
    },
  );

  return client;
}

/** Versioned API client (NEXT_PUBLIC_API_URL, e.g. http://localhost:8000/api/v1). */
export const apiClient = createHttpClient(appConfig.apiUrl);

/** Laravel application root client, used only for Sanctum endpoints. */
export const backendClient = createHttpClient(appConfig.backendUrl);
