import { AxiosError, CanceledError } from "axios";
import { describe, expect, it } from "vitest";

import { ApiError, normalizeApiError } from "@/lib/api/api-error";

const requestId = "01M9T6XFGXA9T95J04BAR3ET7R";

function httpError(
  status: number,
  code: string,
  message: string,
  fields: Record<string, string[]> | null = null,
) {
  return {
    isAxiosError: true,
    response: {
      status,
      headers: { "retry-after": "60" },
      data: {
        success: false,
        message,
        data: null,
        meta: null,
        errors: { code, fields },
        request_id: requestId,
      },
    },
  };
}

describe("API error normalization", () => {
  it("preserves an existing ApiError", () => {
    const error = new ApiError("Test", { code: "TEST" });

    expect(normalizeApiError(error)).toBe(error);
  });

  it("normalizes unknown errors safely", () => {
    const error = normalizeApiError(new Error("Sensitive internal information"));

    expect(error.code).toBe("UNKNOWN_ERROR");
    expect(error.message).not.toContain("Sensitive");
  });

  it("handles network failures", () => {
    const error = normalizeApiError(new AxiosError("Network Error", "ERR_NETWORK"));

    expect(error.code).toBe("NETWORK_ERROR");
  });

  it("handles request timeouts", () => {
    const error = normalizeApiError(new AxiosError("Timeout", "ECONNABORTED"));

    expect(error.code).toBe("REQUEST_TIMEOUT");
  });

  it("handles cancelled requests", () => {
    expect(normalizeApiError(new CanceledError()).code).toBe("REQUEST_CANCELLED");
  });

  it("handles authentication errors", () => {
    const error = normalizeApiError(httpError(401, "UNAUTHENTICATED", "Unauthenticated"));

    expect(error.isAuthenticationError).toBe(true);
    expect(error.requestId).toBe(requestId);
  });

  it("handles forbidden requests", () => {
    const error = normalizeApiError(httpError(403, "FORBIDDEN", "Forbidden"));

    expect(error.isForbidden).toBe(true);
  });

  it("preserves validation field errors", () => {
    const error = normalizeApiError(
      httpError(422, "VALIDATION_ERROR", "Invalid data", {
        email: ["Email is required."],
      }),
    );

    expect(error.isValidationError).toBe(true);
    expect(error.fields?.email).toEqual(["Email is required."]);
  });

  it("preserves rate limit retry information", () => {
    const error = normalizeApiError(httpError(429, "RATE_LIMIT_EXCEEDED", "Too many requests"));

    expect(error.isRateLimited).toBe(true);
    expect(error.retryAfter).toBe(60);
  });

  it("hides internal server diagnostics", () => {
    const error = normalizeApiError(httpError(500, "INTERNAL_SERVER_ERROR", "SQL password secret"));

    expect(error.isServerError).toBe(true);
    expect(error.message).not.toContain("secret");
    expect(error.fields).toBeNull();
  });

  it("handles malformed HTTP responses", () => {
    const error = normalizeApiError({
      isAxiosError: true,
      response: {
        status: 502,
        headers: {},
        data: "<html>Bad gateway</html>",
      },
    });

    expect(error.code).toBe("INVALID_RESPONSE");
    expect(error.status).toBe(502);
  });
});
