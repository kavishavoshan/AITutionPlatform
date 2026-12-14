/*
 * Regression tests for the AIT-018 release-correction round:
 * already-authenticated login handling and authentication race protection.
 */
import { act, renderHook, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import {
  QueryClientProvider,
  useMutation,
  useQuery,
  type QueryClient,
} from "@tanstack/react-query";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { LoginPage } from "@/features/auth/components/login-page";
import { useLogin } from "@/hooks/auth/use-login";
import { useLogout } from "@/hooks/auth/use-logout";
import { useSession } from "@/hooks/auth/use-session";
import { ApiError } from "@/lib/api/api-error";
import { apiClient } from "@/lib/api-client";
import { clearOtherTenantQueries } from "@/lib/auth/session-cache";
import { queryKeys } from "@/lib/query-keys";
import * as authService from "@/services/auth/auth-service";
import type { SessionState } from "@/types/auth";

import { TENANT_A, TENANT_B, errorEnvelope, makeUser } from "../../helpers/auth-fixtures";
import { mockHttp } from "../../helpers/http-mock";
import { navigation, resetNavigation, setLocation } from "../../helpers/navigation-mock";
import { createTestQueryClient, renderWithProviders, resetTestLocale } from "../../helpers/render";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/auth/auth-service");
vi.mock("sonner", () => ({ toast: { info: vi.fn(), error: vi.fn(), success: vi.fn() } }));

const service = vi.mocked(authService);
const credentialsRejected = () =>
  new ApiError("Validation failed.", {
    status: 422,
    code: "VALIDATION_ERROR",
    fields: { email: ["The provided credentials are invalid."] },
  });
const unauthenticated = () => new ApiError("x", { status: 401, code: "UNAUTHENTICATED" });

function wrapper(client: QueryClient) {
  return function Wrapper({ children }: { children: ReactNode }) {
    return <QueryClientProvider client={client}>{children}</QueryClientProvider>;
  };
}

const session = (client: QueryClient) =>
  client.getQueryData<SessionState>(queryKeys.auth.session());

async function submitLogin() {
  const user = userEvent.setup();
  await user.type(screen.getByLabelText("Email address"), "nimal@example.com");
  await user.type(screen.getByLabelText("Password"), "secret");
  await user.click(screen.getByRole("button", { name: "Sign in" }));
}

let http: ReturnType<typeof mockHttp> | null = null;

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
  service.initializeCsrfProtection.mockResolvedValue();
});

afterEach(() => {
  http?.restore();
  http = null;
});

describe("Already-authenticated login (HTTP 422 + session revalidation)", () => {
  it("does not show invalid credentials when the session is confirmed authenticated", async () => {
    const { toast } = await import("sonner");
    const existing = makeUser();
    service.login.mockRejectedValue(
      new ApiError("Validation failed.", {
        status: 422,
        code: "VALIDATION_ERROR",
        fields: { email: ["Please log out before signing in again."] },
      }),
    );
    service.getCurrentUser.mockResolvedValue(existing);
    setLocation("/login");
    const { client } = renderWithProviders(
      <LoginPage />,
      createTestQueryClient({ status: "unauthenticated", reason: null }),
    );

    await submitLogin();

    await waitFor(() =>
      expect(session(client)).toEqual({ status: "authenticated", user: existing }),
    );
    expect(screen.queryByText("The email address or password is incorrect.")).toBeNull();
    expect(toast.info).toHaveBeenCalledWith(
      "You are already signed in. Continuing to your workspace...",
    );
    await waitFor(() => expect(navigation.router.replace).toHaveBeenCalledWith("/t/alpha-tuition"));
  });

  it("still reports invalid credentials when revalidation confirms no session", async () => {
    service.login.mockRejectedValue(credentialsRejected());
    service.getCurrentUser.mockRejectedValue(unauthenticated());
    setLocation("/login");
    renderWithProviders(
      <LoginPage />,
      createTestQueryClient({ status: "unauthenticated", reason: null }),
    );

    await submitLogin();

    expect(
      await screen.findByText("The email address or password is incorrect."),
    ).toBeInTheDocument();
    expect(service.getCurrentUser).toHaveBeenCalledTimes(1);
  });

  it("keeps the original 422 when revalidation is inconclusive (network error)", async () => {
    service.login.mockRejectedValue(credentialsRejected());
    service.getCurrentUser.mockRejectedValue(new ApiError("x", { code: "NETWORK_ERROR" }));
    const client = createTestQueryClient({ status: "unauthenticated", reason: null });

    const { result } = renderHook(() => useLogin(), { wrapper: wrapper(client) });

    const error = await act(() =>
      result.current.mutateAsync({ email: "a@example.com", password: "x" }).catch((e) => e),
    );

    expect(error.code).toBe("VALIDATION_ERROR");
    expect(session(client)?.status).toBe("unauthenticated");
  });

  it("does not revalidate for non-422 login failures", async () => {
    service.login.mockRejectedValue(
      new ApiError("x", { status: 429, code: "RATE_LIMIT_EXCEEDED" }),
    );
    const client = createTestQueryClient({ status: "unauthenticated", reason: null });

    const { result } = renderHook(() => useLogin(), { wrapper: wrapper(client) });
    await act(() =>
      result.current.mutateAsync({ email: "a@example.com", password: "x" }).catch(() => null),
    );

    expect(service.getCurrentUser).not.toHaveBeenCalled();
  });
});

describe("Stale responses from a previous session", () => {
  it("a delayed 401 from a request of the previous session does not end the new session", async () => {
    // Real Axios client: the request starts under user A's session.
    let respond: () => void = () => undefined;
    http = mockHttp(() => ({ status: 401, data: errorEnvelope("UNAUTHENTICATED", "x") }));
    const originalAdapter = apiClient.defaults.adapter;
    apiClient.defaults.adapter = (config) =>
      new Promise((resolve, reject) => {
        respond = () => {
          if (typeof originalAdapter === "function") {
            originalAdapter(config).then(resolve, reject);
          }
        };
      });

    const userA = makeUser();
    const userB = makeUser({ public_id: "01KCDSER000000000000000002", name: "Kamala Silva" });
    const client = createTestQueryClient({ status: "authenticated", user: userA });
    service.logout.mockResolvedValue();
    service.login.mockResolvedValue(userB);

    // A business mutation in flight for user A (mutations are not cancelled on logout).
    const { result: mutation } = renderHook(
      () => useMutation({ mutationFn: () => apiClient.post("/tenants/alpha-tuition/students") }),
      { wrapper: wrapper(client) },
    );
    const { result: logout } = renderHook(() => useLogout(), { wrapper: wrapper(client) });
    const { result: login } = renderHook(() => useLogin(), { wrapper: wrapper(client) });

    act(() => mutation.current.mutate());
    await act(() => logout.current.mutateAsync());
    await act(() => login.current.mutateAsync({ email: "b@example.com", password: "x" }));

    await act(async () => respond());
    await waitFor(() => expect(mutation.current.isError).toBe(true));

    expect(session(client)).toEqual({ status: "authenticated", user: userB });
  });

  it("a 401 from a request of the current session still ends it as expired", async () => {
    http = mockHttp(() => ({ status: 401, data: errorEnvelope("UNAUTHENTICATED", "x") }));
    const client = createTestQueryClient({ status: "authenticated", user: makeUser() });

    const { result } = renderHook(
      () =>
        useQuery({
          queryKey: ["tenant", TENANT_A.public_id, "students"],
          queryFn: () => apiClient.get("/tenants/alpha-tuition/students"),
        }),
      { wrapper: wrapper(client) },
    );

    await waitFor(() => expect(result.current.isError).toBe(true));
    await waitFor(() =>
      expect(session(client)).toEqual({ status: "unauthenticated", reason: "expired" }),
    );
  });

  it("a stale 419 from a previous session does not trigger revalidation", async () => {
    let respond: () => void = () => undefined;
    http = mockHttp(() => ({ status: 419, data: errorEnvelope("SESSION_EXPIRED", "x") }));
    const originalAdapter = apiClient.defaults.adapter;
    apiClient.defaults.adapter = (config) =>
      new Promise((resolve, reject) => {
        respond = () => {
          if (typeof originalAdapter === "function") {
            originalAdapter(config).then(resolve, reject);
          }
        };
      });
    const client = createTestQueryClient({ status: "authenticated", user: makeUser() });
    service.logout.mockResolvedValue();
    service.login.mockResolvedValue(makeUser());

    // A mounted session observer would refetch /auth/me if the 419 were handled.
    renderHook(() => useSession(), { wrapper: wrapper(client) });
    const { result: mutation } = renderHook(
      () => useMutation({ mutationFn: () => apiClient.post("/x") }),
      { wrapper: wrapper(client) },
    );
    const { result: logout } = renderHook(() => useLogout(), { wrapper: wrapper(client) });
    const { result: login } = renderHook(() => useLogin(), { wrapper: wrapper(client) });

    act(() => mutation.current.mutate());
    await act(() => logout.current.mutateAsync());
    await act(() => login.current.mutateAsync({ email: "a@example.com", password: "x" }));
    service.getCurrentUser.mockClear();
    await act(async () => respond());
    await waitFor(() => expect(mutation.current.isError).toBe(true));
    await new Promise((resolve) => setTimeout(resolve, 20));

    expect(service.getCurrentUser).not.toHaveBeenCalled();
  });
});

describe("Tenant switching with requests in flight", () => {
  it("a slow response for the previous tenant cannot repopulate the cache", async () => {
    const client = createTestQueryClient({ status: "authenticated", user: makeUser() });
    let resolveStale: (value: string[]) => void = () => undefined;

    renderHook(
      () =>
        useQuery({
          queryKey: ["tenant", TENANT_A.public_id, "students"],
          queryFn: () => new Promise<string[]>((resolve) => (resolveStale = resolve)),
        }),
      { wrapper: wrapper(client) },
    );

    await act(() =>
      clearOtherTenantQueries(client, { publicId: TENANT_B.public_id, slug: TENANT_B.slug }),
    );
    await act(async () => resolveStale(["alpha student"]));

    expect(client.getQueryData(["tenant", TENANT_A.public_id, "students"])).toBeUndefined();
  });
});
