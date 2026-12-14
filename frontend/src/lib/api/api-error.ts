import axios from "axios";

import { API_ERROR_CODES } from "@/constants/api-errors";
import { apiErrorResponseSchema } from "@/lib/api/schemas";
import type { ApiValidationErrors } from "@/types/api";

interface ApiErrorOptions {
  code: string;
  status?: number | null;
  requestId?: string | null;
  fields?: ApiValidationErrors | null;
  retryAfter?: number | null;
}

export class ApiError extends Error {
  readonly code: string;
  readonly status: number | null;
  readonly requestId: string | null;
  readonly fields: ApiValidationErrors | null;
  readonly retryAfter: number | null;

  constructor(message: string, options: ApiErrorOptions) {
    super(message);

    this.name = "ApiError";
    this.code = options.code;
    this.status = options.status ?? null;
    this.requestId = options.requestId ?? null;
    this.fields = options.fields ?? null;
    this.retryAfter = options.retryAfter ?? null;
  }

  get isValidationError(): boolean {
    return this.status === 422;
  }

  get isAuthenticationError(): boolean {
    return this.status === 401;
  }

  get isForbidden(): boolean {
    return this.status === 403;
  }

  get isRateLimited(): boolean {
    return this.status === 429;
  }

  get isServerError(): boolean {
    return this.status !== null && this.status >= 500;
  }
}

export function normalizeApiError(error: unknown): ApiError {
  if (error instanceof ApiError) {
    return error;
  }

  if (!axios.isAxiosError(error)) {
    return new ApiError("An unexpected error occurred.", { code: API_ERROR_CODES.UNKNOWN_ERROR });
  }

  if (axios.isCancel(error)) {
    return new ApiError("Request cancelled.", { code: API_ERROR_CODES.REQUEST_CANCELLED });
  }

  if (error.code === "ECONNABORTED" || error.code === "ETIMEDOUT") {
    return new ApiError("The request timed out. Please try again.", {
      code: API_ERROR_CODES.REQUEST_TIMEOUT,
    });
  }

  if (!error.response) {
    return new ApiError("Unable to connect to the server.", {
      code: API_ERROR_CODES.NETWORK_ERROR,
    });
  }

  const status = error.response.status;

  const parsed = apiErrorResponseSchema.safeParse(error.response.data);

  const retryHeader = error.response.headers["retry-after"];

  const retrySeconds =
    typeof retryHeader === "string" || typeof retryHeader === "number" ? Number(retryHeader) : NaN;

  const retryAfter = Number.isFinite(retrySeconds) && retrySeconds >= 0 ? retrySeconds : null;

  if (parsed.success) {
    return new ApiError(
      status >= 500 ? "An unexpected server error occurred." : parsed.data.message,
      {
        code: parsed.data.errors.code,
        status,
        requestId: parsed.data.request_id,
        fields: status >= 500 ? null : parsed.data.errors.fields,
        retryAfter,
      },
    );
  }

  return new ApiError("The server returned an unexpected response.", {
    code: API_ERROR_CODES.INVALID_RESPONSE,
    status,
    retryAfter,
  });
}
