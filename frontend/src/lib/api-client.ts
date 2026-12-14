import axios from "axios";

import { appConfig } from "@/config/app";
import { normalizeApiError } from "@/lib/api/api-error";

export const apiClient = axios.create({
  baseURL: appConfig.apiUrl,
  timeout: 30000,
  headers: {
    Accept: "application/json",
  },
});

apiClient.interceptors.response.use(
  (response) => response,
  (error: unknown) => Promise.reject(normalizeApiError(error)),
);
