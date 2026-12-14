import { act, renderHook, waitFor } from "@testing-library/react";
import { QueryClientProvider, useQuery, type QueryClient } from "@tanstack/react-query";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { useLogin } from "@/hooks/auth/use-login";
import { useLogout } from "@/hooks/auth/use-logout";
import { useSession } from "@/hooks/auth/use-session";
import { ApiError } from "@/lib/api/api-error";
import { queryKeys } from "@/lib/query-keys";
import * as authService from "@/services/auth/auth-service";
import type { SessionState } from "@/types/auth";

import { makeUser } from "../../helpers/auth-fixtures";
import { createTestQueryClient } from "../../helpers/render";

vi.mock("@/services/auth/auth-service");

const service = vi.mocked(authService);

function apiError(status: number | null, code: string) {
  return new ApiError("error", { status, code });
}

function wrapper(client: QueryClient) {
  return function Wrapper({ children }: { children: ReactNode }) {
    return <QueryClientProvider client={client}>{children}</QueryClientProvider>;
  };
}

function sessionData(client: QueryClient) {
  return client.getQueryData<SessionState>(queryKeys.auth.session());
}

beforeEach(() => {
  vi.resetAllMocks();
});

describe("Session restoration", () => {
  it("starts in a loading state and restores an authenticated session", async () => {
    const user = makeUser();
    service.getCurrentUser.mockResolvedValue(user);
    const client = createTestQueryClient();

    const { result } = renderHook(() => useSession(), { wrapper: wrapper(client) });

    expect(result.current.status).toBe("loading");
    await waitFor(() => expect(result.current.status).toBe("authenticated"));
    expect(result.current.user).toEqual(user);
  });

  it("treats HTTP 401 as a confirmed unauthenticated state", async () => {
    service.getCurrentUser.mockRejectedValue(apiError(401, "UNAUTHENTICATED"));
    const client = createTestQueryClient();

    const { result } = renderHook(() => useSession(), { wrapper: wrapper(client) });

    await waitFor(() => expect(result.current.status).toBe("unauthenticated"));
    expect(result.current.endReason).toBeNull();
  });

  it.each([
    ["network failure", apiError(null, "NETWORK_ERROR")],
    ["malformed response", apiError(null, "INVALID_RESPONSE")],
    ["server error", apiError(500, "INTERNAL_SERVER_ERROR")],
    ["rate limit", apiError(429, "RATE_LIMIT_EXCEEDED")],
  ])("does not treat a %s as a logout", async (_label, error) => {
    service.getCurrentUser.mockRejectedValue(error);
    const client = createTestQueryClient();

    const { result } = renderHook(() => useSession(), { wrapper: wrapper(client) });

    await waitFor(() => expect(result.current.status).toBe("error"));
    expect(sessionData(client)).toBeUndefined();
  });

  it("keeps the confirmed session when a background refresh fails", async () => {
    const user = makeUser();
    service.getCurrentUser.mockResolvedValueOnce(user);
    const client = createTestQueryClient();

    const { result } = renderHook(() => useSession(), { wrapper: wrapper(client) });
    await waitFor(() => expect(result.current.status).toBe("authenticated"));

    service.getCurrentUser.mockRejectedValueOnce(apiError(null, "NETWORK_ERROR"));
    await act(async () => {
      await result.current.refresh();
    });

    expect(result.current.status).toBe("authenticated");
    expect(result.current.user).toEqual(user);
  });

  it("shares one /auth/me request between multiple consumers", async () => {
    service.getCurrentUser.mockResolvedValue(makeUser());
    const client = createTestQueryClient();

    renderHook(
      () => {
        useSession();
        useSession();
        return useSession();
      },
      { wrapper: wrapper(client) },
    );

    await waitFor(() => expect(sessionData(client)?.status).toBe("authenticated"));
    expect(service.getCurrentUser).toHaveBeenCalledTimes(1);
  });
});

describe("Login", () => {
  it("initializes CSRF protection before submitting credentials", async () => {
    const order: string[] = [];
    const user = makeUser();
    service.initializeCsrfProtection.mockImplementation(async () => {
      order.push("csrf");
    });
    service.login.mockImplementation(async () => {
      order.push("login");
      return user;
    });
    const client = createTestQueryClient({ status: "unauthenticated", reason: null });

    const { result } = renderHook(() => useLogin(), { wrapper: wrapper(client) });

    await act(async () => {
      await result.current.mutateAsync({ email: "nimal@example.com", password: "secret" });
    });

    expect(order).toEqual(["csrf", "login"]);
    expect(sessionData(client)).toEqual({ status: "authenticated", user });
  });

  it("does not submit credentials when CSRF initialization fails", async () => {
    service.initializeCsrfProtection.mockRejectedValue(apiError(null, "NETWORK_ERROR"));
    const client = createTestQueryClient({ status: "unauthenticated", reason: null });

    const { result } = renderHook(() => useLogin(), { wrapper: wrapper(client) });

    await act(async () => {
      await result.current
        .mutateAsync({ email: "nimal@example.com", password: "secret" })
        .catch(() => undefined);
    });

    expect(service.login).not.toHaveBeenCalled();
    expect(sessionData(client)?.status).toBe("unauthenticated");
  });

  it("never retries a failed login automatically", async () => {
    service.initializeCsrfProtection.mockResolvedValue();
    service.login.mockRejectedValue(apiError(500, "INTERNAL_SERVER_ERROR"));
    const client = createTestQueryClient({ status: "unauthenticated", reason: null });

    const { result } = renderHook(() => useLogin(), { wrapper: wrapper(client) });

    await act(async () => {
      await result.current.mutateAsync({ email: "a@example.com", password: "x" }).catch(() => {});
    });

    expect(service.login).toHaveBeenCalledTimes(1);
    expect(service.initializeCsrfProtection).toHaveBeenCalledTimes(1);
  });

  it("clears cached data from any previous session on success", async () => {
    const client = createTestQueryClient({ status: "unauthenticated", reason: null });
    client.setQueryData(["tenant", "01KCTENANTA000000000000000", "students"], ["stale"]);
    service.initializeCsrfProtection.mockResolvedValue();
    service.login.mockResolvedValue(makeUser());

    const { result } = renderHook(() => useLogin(), { wrapper: wrapper(client) });

    await act(async () => {
      await result.current.mutateAsync({ email: "a@example.com", password: "x" });
    });

    expect(
      client.getQueryData(["tenant", "01KCTENANTA000000000000000", "students"]),
    ).toBeUndefined();
  });
});

describe("Logout", () => {
  function authenticatedClient() {
    const client = createTestQueryClient({ status: "authenticated", user: makeUser() });
    client.setQueryData(queryKeys.auth.tenants("01KCDSER000000000000000001"), ["tenant"]);
    client.setQueryData(["tenant", "01KCTENANTA000000000000000", "classes"], ["class"]);
    client.setQueryData(queryKeys.system.health(), { status: "healthy" });
    return client;
  }

  it("clears authenticated and tenant state after backend confirmation", async () => {
    service.logout.mockResolvedValue();
    const client = authenticatedClient();

    const { result } = renderHook(() => useLogout(), { wrapper: wrapper(client) });
    await act(async () => {
      await result.current.mutateAsync();
    });

    expect(sessionData(client)).toEqual({ status: "unauthenticated", reason: "signed_out" });
    expect(
      client.getQueryData(queryKeys.auth.tenants("01KCDSER000000000000000001")),
    ).toBeUndefined();
    expect(
      client.getQueryData(["tenant", "01KCTENANTA000000000000000", "classes"]),
    ).toBeUndefined();
    // Public, user-independent data may remain.
    expect(client.getQueryData(queryKeys.system.health())).toEqual({ status: "healthy" });
  });

  it("treats an already unauthenticated backend session (401) as signed out", async () => {
    service.logout.mockRejectedValue(apiError(401, "UNAUTHENTICATED"));
    const client = authenticatedClient();

    const { result } = renderHook(() => useLogout(), { wrapper: wrapper(client) });
    await act(async () => {
      await result.current.mutateAsync();
    });

    expect(sessionData(client)?.status).toBe("unauthenticated");
  });

  it.each([
    ["network failure", apiError(null, "NETWORK_ERROR")],
    ["server error", apiError(500, "INTERNAL_SERVER_ERROR")],
    ["CSRF failure", apiError(419, "SESSION_EXPIRED")],
  ])("keeps the user signed in after a %s", async (_label, error) => {
    service.logout.mockRejectedValue(error);
    service.getCurrentUser.mockResolvedValue(makeUser());
    const client = authenticatedClient();

    const { result } = renderHook(() => useLogout(), { wrapper: wrapper(client) });
    await act(async () => {
      await result.current.mutateAsync().catch(() => undefined);
    });

    expect(sessionData(client)?.status).toBe("authenticated");
    expect(service.logout).toHaveBeenCalledTimes(1);
  });
});

describe("Global authentication error handling", () => {
  function setup() {
    const client = createTestQueryClient({ status: "authenticated", user: makeUser() });
    client.setQueryData(["tenant", "01KCTENANTA000000000000000", "classes"], ["class"]);
    return client;
  }

  async function runFailingQuery(client: QueryClient, error: ApiError) {
    const { result } = renderHook(
      () =>
        useQuery({
          queryKey: ["tenant", "01KCTENANTA000000000000000", "students"],
          queryFn: () => Promise.reject(error),
        }),
      { wrapper: wrapper(client) },
    );

    await waitFor(() => expect(result.current.isError).toBe(true));
  }

  it("ends the session as expired on 401 from a private request", async () => {
    const client = setup();

    await runFailingQuery(client, apiError(401, "UNAUTHENTICATED"));

    await waitFor(() =>
      expect(sessionData(client)).toEqual({ status: "unauthenticated", reason: "expired" }),
    );
    expect(
      client.getQueryData(["tenant", "01KCTENANTA000000000000000", "classes"]),
    ).toBeUndefined();
  });

  it.each([
    [403, "FORBIDDEN"],
    [404, "NOT_FOUND"],
    [429, "RATE_LIMIT_EXCEEDED"],
    [500, "INTERNAL_SERVER_ERROR"],
    [null, "NETWORK_ERROR"],
  ])("does not log out on HTTP %s", async (status, code) => {
    const client = setup();

    await runFailingQuery(client, apiError(status, code));

    expect(sessionData(client)?.status).toBe("authenticated");
    expect(client.getQueryData(["tenant", "01KCTENANTA000000000000000", "classes"])).toEqual([
      "class",
    ]);
  });

  it("revalidates the session on 419 instead of logging out", async () => {
    const client = setup();
    service.getCurrentUser.mockResolvedValue(makeUser());
    renderHook(() => useSession(), { wrapper: wrapper(client) });

    await runFailingQuery(client, apiError(419, "SESSION_EXPIRED"));

    await waitFor(() => expect(service.getCurrentUser).toHaveBeenCalled());
    expect(sessionData(client)?.status).toBe("authenticated");
  });

  it("revalidation after 419 detects a lost session", async () => {
    const client = setup();
    service.getCurrentUser.mockRejectedValue(apiError(401, "UNAUTHENTICATED"));
    renderHook(() => useSession(), { wrapper: wrapper(client) });

    await runFailingQuery(client, apiError(419, "SESSION_EXPIRED"));

    await waitFor(() => expect(sessionData(client)?.status).toBe("unauthenticated"));
  });

  it("prevents a stale in-flight response from repopulating cleared data", async () => {
    const client = setup();
    let resolveStale: (value: string[]) => void = () => undefined;

    renderHook(
      () =>
        useQuery({
          queryKey: ["tenant", "01KCTENANTA000000000000000", "students"],
          queryFn: () =>
            new Promise<string[]>((resolve) => {
              resolveStale = resolve;
            }),
        }),
      { wrapper: wrapper(client) },
    );

    const { result } = renderHook(() => useLogout(), { wrapper: wrapper(client) });
    service.logout.mockResolvedValue();

    await act(async () => {
      await result.current.mutateAsync();
    });

    await act(async () => {
      resolveStale(["private student"]);
    });

    expect(
      client.getQueryData(["tenant", "01KCTENANTA000000000000000", "students"]),
    ).toBeUndefined();
  });
});
