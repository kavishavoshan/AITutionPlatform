import { afterEach, describe, expect, it } from "vitest";

import { ApiError } from "@/lib/api/api-error";
import { apiClient, backendClient } from "@/lib/api-client";
import {
  getAvailableTenants,
  getCurrentUser,
  getTenantContext,
  initializeCsrfProtection,
  login,
  logout,
} from "@/services/auth/auth-service";

import {
  REQUEST_ID,
  TENANT_A,
  errorEnvelope,
  makeContext,
  makeUser,
  successEnvelope,
} from "../../helpers/auth-fixtures";
import { mockHttp, networkError } from "../../helpers/http-mock";

let http: ReturnType<typeof mockHttp> | null = null;

afterEach(() => {
  http?.restore();
  http = null;
});

describe("Sanctum client configuration", () => {
  it.each([
    ["api", apiClient],
    ["backend", backendClient],
  ])("%s client sends credentials and the XSRF header", (_name, client) => {
    expect(client.defaults.withCredentials).toBe(true);
    expect(client.defaults.withXSRFToken).toBe(true);
    expect(client.defaults.xsrfCookieName).toBe("XSRF-TOKEN");
    expect(client.defaults.xsrfHeaderName).toBe("X-XSRF-TOKEN");
    expect(client.defaults.headers.Authorization).toBeUndefined();
  });

  it("uses the API base path for API calls and the application root for Sanctum", () => {
    expect(apiClient.defaults.baseURL).toBe("http://localhost:8000/api/v1");
    expect(backendClient.defaults.baseURL).toBe("http://localhost:8000");
  });
});

describe("Authentication service", () => {
  it("requests the CSRF cookie from the Laravel application root", async () => {
    http = mockHttp(() => ({ status: 204 }));

    await initializeCsrfProtection();

    expect(http.requests).toHaveLength(1);
    expect(http.requests[0]?.method).toBe("GET");
    expect(http.requests[0]?.url).toBe("http://localhost:8000/sanctum/csrf-cookie");
    expect(http.requests[0]?.config.withCredentials).toBe(true);
  });

  it("posts only email and password to the login endpoint", async () => {
    const user = makeUser();
    http = mockHttp(() => ({ status: 200, data: successEnvelope(user) }));

    await expect(login({ email: "nimal@example.com", password: "secret" })).resolves.toEqual(user);

    const request = http.requests[0];
    expect(request?.method).toBe("POST");
    expect(request?.url).toBe("http://localhost:8000/api/v1/auth/login");
    expect(JSON.parse(String(request?.config.data))).toEqual({
      email: "nimal@example.com",
      password: "secret",
    });
    expect(request?.config.withXSRFToken).toBe(true);
  });

  it("normalizes invalid credentials (422) with field errors", async () => {
    http = mockHttp(() => ({
      status: 422,
      data: errorEnvelope("VALIDATION_ERROR", "Validation failed.", {
        email: ["The provided credentials are invalid."],
      }),
    }));

    const error = await login({ email: "a@example.com", password: "wrong" }).catch((e) => e);

    expect(error).toBeInstanceOf(ApiError);
    expect(error.status).toBe(422);
    expect(error.fields).toEqual({ email: ["The provided credentials are invalid."] });
  });

  it("captures Retry-After on rate-limited login", async () => {
    http = mockHttp(() => ({
      status: 429,
      data: errorEnvelope("RATE_LIMIT_EXCEEDED", "Too many requests."),
      headers: { "retry-after": "42" },
    }));

    const error = await login({ email: "a@example.com", password: "x" }).catch((e) => e);

    expect(error.status).toBe(429);
    expect(error.retryAfter).toBe(42);
  });

  it("rejects malformed success responses", async () => {
    http = mockHttp(() => ({ status: 200, data: successEnvelope({ id: 1 }) }));

    const error = await getCurrentUser().catch((e) => e);

    expect(error).toBeInstanceOf(ApiError);
    expect(error.code).toBe("INVALID_RESPONSE");
    expect(error.requestId).toBe(REQUEST_ID);
  });

  it("reports network failures without a status", async () => {
    http = mockHttp((config) => networkError(config));

    const error = await getCurrentUser().catch((e) => e);

    expect(error.code).toBe("NETWORK_ERROR");
    expect(error.status).toBeNull();
  });

  it("logs out through the backend", async () => {
    http = mockHttp(() => ({
      status: 200,
      data: successEnvelope(null, "Signed out successfully."),
    }));

    await logout();

    expect(http.requests[0]?.method).toBe("POST");
    expect(http.requests[0]?.url).toBe("http://localhost:8000/api/v1/auth/logout");
  });

  it("loads available tenants", async () => {
    http = mockHttp(() => ({ status: 200, data: successEnvelope([TENANT_A]) }));

    await expect(getAvailableTenants()).resolves.toEqual([TENANT_A]);
    expect(http.requests[0]?.url).toBe("http://localhost:8000/api/v1/auth/tenants");
  });

  it("loads tenant context for a validated slug", async () => {
    const context = makeContext(["tutor"]);
    http = mockHttp(() => ({ status: 200, data: successEnvelope(context) }));

    await expect(getTenantContext("alpha-tuition")).resolves.toEqual(context);
    expect(http.requests[0]?.url).toBe(
      "http://localhost:8000/api/v1/tenants/alpha-tuition/auth/context",
    );
  });

  it("fails closed for malformed slugs without sending a request", async () => {
    http = mockHttp(() => ({ status: 200, data: successEnvelope(makeContext(["tutor"])) }));

    for (const slug of ["../auth/me", "Alpha", "a/b", ""]) {
      const error = await getTenantContext(slug).catch((e) => e);
      expect(error.status).toBe(404);
    }

    expect(http.requests).toHaveLength(0);
  });

  it("rejects a context for a different tenant than requested", async () => {
    http = mockHttp(() => ({ status: 200, data: successEnvelope(makeContext(["tutor"])) }));

    const error = await getTenantContext("beta-academy").catch((e) => e);

    expect(error.code).toBe("INVALID_RESPONSE");
  });

  it.each([
    [403, "FORBIDDEN"],
    [404, "NOT_FOUND"],
    [401, "UNAUTHENTICATED"],
  ])("propagates tenant context HTTP %i", async (status, code) => {
    http = mockHttp(() => ({ status, data: errorEnvelope(code, "Error.") }));

    const error = await getTenantContext("alpha-tuition").catch((e) => e);

    expect(error.status).toBe(status);
    expect(error.code).toBe(code);
  });
});
