/*
 * Regression tests for defects found in the AIT-018 independent review.
 */
import { act, renderHook, waitFor } from "@testing-library/react";
import { QueryClientProvider, type QueryClient } from "@tanstack/react-query";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { LoginPage } from "@/features/auth/components/login-page";
import { useLogin } from "@/hooks/auth/use-login";
import { useSession } from "@/hooks/auth/use-session";
import { ApiError } from "@/lib/api/api-error";
import { currentUserSchema } from "@/lib/auth/schemas";
import { resolvePostLoginDestination } from "@/lib/auth/workspaces";
import { queryKeys } from "@/lib/query-keys";
import * as authService from "@/services/auth/auth-service";
import type { SessionState } from "@/types/auth";

import { PLATFORM_ADMIN_GRANTS, TENANT_A, TENANT_B, makeUser } from "../../helpers/auth-fixtures";
import { resetNavigation, setLocation } from "../../helpers/navigation-mock";
import { createTestQueryClient, renderWithProviders, resetTestLocale } from "../../helpers/render";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/auth/auth-service");

const service = vi.mocked(authService);
const unauthenticatedError = () => new ApiError("x", { status: 401, code: "UNAUTHENTICATED" });

function wrapper(client: QueryClient) {
  return function Wrapper({ children }: { children: ReactNode }) {
    return <QueryClientProvider client={client}>{children}</QueryClientProvider>;
  };
}

const session = (client: QueryClient) =>
  client.getQueryData<SessionState>(queryKeys.auth.session());

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
});

describe("Review finding: in-flight /auth/me racing a successful login", () => {
  it("a pre-login 401 resolving after login does not overwrite the new session", async () => {
    let rejectStale: (error: unknown) => void = () => undefined;
    service.getCurrentUser.mockImplementationOnce(
      () => new Promise((_resolve, reject) => (rejectStale = reject)),
    );
    const user = makeUser();
    service.initializeCsrfProtection.mockResolvedValue();
    service.login.mockResolvedValue(user);
    const client = createTestQueryClient();

    const { result } = renderHook(() => ({ session: useSession(), login: useLogin() }), {
      wrapper: wrapper(client),
    });

    await act(async () => {
      await result.current.login.mutateAsync({ email: "a@example.com", password: "x" });
    });

    await act(async () => rejectStale(unauthenticatedError()));

    expect(session(client)).toEqual({ status: "authenticated", user });
    expect(result.current.session.status).toBe("authenticated");
  });
});

describe("Review finding: expiry detected by session revalidation", () => {
  it("marks a lost confirmed session as expired", async () => {
    const client = createTestQueryClient({ status: "authenticated", user: makeUser() });
    service.getCurrentUser.mockRejectedValue(unauthenticatedError());

    const { result } = renderHook(() => useSession(), { wrapper: wrapper(client) });

    await act(async () => {
      await result.current.refresh();
    });

    expect(session(client)).toEqual({ status: "unauthenticated", reason: "expired" });
  });

  it("a guest without a previous session gets no reason", async () => {
    service.getCurrentUser.mockRejectedValue(unauthenticatedError());
    const client = createTestQueryClient();

    const { result } = renderHook(() => useSession(), { wrapper: wrapper(client) });

    await waitFor(() => expect(result.current.status).toBe("unauthenticated"));
    expect(result.current.endReason).toBeNull();
  });
});

describe("Review finding: sticky session end reason", () => {
  it("the login page clears the reason once it has been carried in the URL", async () => {
    setLocation("/login", "reason=signed_out");
    const client = createTestQueryClient({ status: "unauthenticated", reason: "signed_out" });

    renderWithProviders(<LoginPage />, client);

    await waitFor(() =>
      expect(session(client)).toEqual({ status: "unauthenticated", reason: null }),
    );
  });
});

describe("Review finding: return URL belonging to another user", () => {
  it("honours return URLs for the user's own tenants", () => {
    const user = makeUser({ tenants: [TENANT_A, TENANT_B] });

    expect(resolvePostLoginDestination(user, "/t/beta-academy/tutor?x=1")).toBe(
      "/t/beta-academy/tutor?x=1",
    );
    expect(resolvePostLoginDestination(user, "/workspaces")).toBe("/workspaces");
  });

  it("falls back to the default destination for tenants the user cannot access", () => {
    const user = makeUser({ tenants: [TENANT_A] });

    expect(resolvePostLoginDestination(user, "/t/beta-academy/owner")).toBe("/t/alpha-tuition");
    expect(resolvePostLoginDestination(user, "/t/%E0%A4%A/x")).toBe("/t/alpha-tuition");
    expect(resolvePostLoginDestination(user, "/platform-admin/tenants")).toBe("/t/alpha-tuition");
  });

  it("allows platform paths only for platform administrators", () => {
    const admin = makeUser({ ...PLATFORM_ADMIN_GRANTS, tenants: [] });

    expect(resolvePostLoginDestination(admin, "/platform-admin/usage")).toBe(
      "/platform-admin/usage",
    );
  });
});

describe("Review finding: one malformed membership broke the whole session", () => {
  it("drops malformed memberships and keeps valid ones", () => {
    const parsed = currentUserSchema.parse({
      ...makeUser(),
      tenants: [TENANT_A, { ...TENANT_B, slug: "Not A Slug" }, null],
    });

    expect(parsed.tenants).toEqual([TENANT_A]);
  });
});
