import { describe, expect, it } from "vitest";

import { parseApiResponse } from "@/lib/api/parse-response";
import { healthDataSchema } from "@/lib/api/schemas";
import { ApiError } from "@/lib/api/api-error";

const validResponse = {
  success: true,
  message: "API is operational.",
  data: {
    status: "healthy",
    service: "ai-tuition-api",
    api_version: "v1",
    timestamp: "2026-12-14T12:02:24+00:00",
  },
  meta: null,
  errors: null,
  request_id: "01M9T6XFGXA9T95J04BAR3ET7R",
};

describe("API response parsing", () => {
  it("accepts a valid health response", () => {
    const result = parseApiResponse(validResponse, healthDataSchema);

    expect(result.data.status).toBe("healthy");
    expect(result.request_id).toBe(validResponse.request_id);
  });

  it("rejects invalid response data", () => {
    expect(() =>
      parseApiResponse({ ...validResponse, data: { status: "unknown" } }, healthDataSchema),
    ).toThrow(ApiError);
  });

  it("rejects missing request identifiers", () => {
    expect(() =>
      parseApiResponse({ ...validResponse, request_id: undefined }, healthDataSchema),
    ).toThrow(ApiError);
  });

  it("rejects invalid request identifiers", () => {
    expect(() =>
      parseApiResponse({ ...validResponse, request_id: "invalid-id" }, healthDataSchema),
    ).toThrow(ApiError);
  });

  it("rejects unexpected HTML responses", () => {
    expect(() => parseApiResponse("<html>Error</html>", healthDataSchema)).toThrow(ApiError);
  });

  it("preserves a valid request ID when data is invalid", () => {
    try {
      parseApiResponse({ ...validResponse, data: null }, healthDataSchema);

      throw new Error("Expected API response validation failure");
    } catch (error) {
      expect(error).toBeInstanceOf(ApiError);
      expect(error).toMatchObject({
        code: "INVALID_RESPONSE",
        requestId: validResponse.request_id,
      });
    }
  });
});
