import { act, renderHook, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClientProvider, useQuery } from "@tanstack/react-query";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { ChangePasswordPage } from "@/features/auth/components/change-password-page";
import { RequireAuth } from "@/features/auth/components/require-auth";
import {
  PlatformModuleGate,
  TenantModuleGate,
} from "@/features/tenant-admin/components/module-gate";
import {
  PlatformTenantDetailPage,
  PlatformTenantsPage,
} from "@/features/tenant-admin/components/platform-tenants-pages";
import { useGuardedMutationCache } from "@/hooks/tenant-admin/use-guarded-mutation-cache";
import { ApiError } from "@/lib/api/api-error";
import { advanceSessionGeneration } from "@/lib/auth/session-generation";
import { queryKeys } from "@/lib/query-keys";
import * as authService from "@/services/auth/auth-service";
import * as platformService from "@/services/platform/tenants-service";
import type { SessionState } from "@/types/auth";

import { PLATFORM_ADMIN_GRANTS, makeContext, makeUser } from "../../helpers/auth-fixtures";
import { navigation, resetNavigation, setLocation } from "../../helpers/navigation-mock";
import { createTestQueryClient, renderWithProviders, resetTestLocale } from "../../helpers/render";
import { pagination } from "../../helpers/tenant-admin-fixtures";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/auth/auth-service");
vi.mock("@/services/platform/tenants-service");
vi.mock("sonner", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

const auth = vi.mocked(authService);
const platform = vi.mocked(platformService);

const ALPHA = {
  public_id: "01KCTENANTA000000000000000",
  name: "Alpha Tuition",
  slug: "alpha-tuition",
  status: "active" as const,
  timezone: "Asia/Colombo",
  activated_at: "2026-12-01T00:00:00+00:00",
  created_at: "2026-12-01T00:00:00+00:00",
  active_member_count: 4,
};

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
});

describe("Forced password change", () => {
  it("redirects accounts with a temporary password to the change page", async () => {
    setLocation("/t/alpha-tuition/tutor");
    renderWithProviders(
      <RequireAuth>protected</RequireAuth>,
      createTestQueryClient({
        status: "authenticated",
        user: makeUser({ must_change_password: true }),
      }),
    );

    expect(screen.queryByText("protected")).toBeNull();
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/change-password?returnTo=%2Ft%2Falpha-tuition%2Ftutor",
      ),
    );
  });

  it("does not redirect away from the change password page itself", () => {
    setLocation("/change-password");
    renderWithProviders(
      <RequireAuth>change form</RequireAuth>,
      createTestQueryClient({
        status: "authenticated",
        user: makeUser({ must_change_password: true }),
      }),
    );

    expect(screen.getByText("change form")).toBeInTheDocument();
    expect(navigation.router.replace).not.toHaveBeenCalled();
  });

  it("changes the password, revalidates the session and continues", async () => {
    const user = userEvent.setup();
    setLocation("/change-password", "returnTo=%2Ft%2Falpha-tuition%2Ftutor");
    auth.changePassword.mockResolvedValue();
    auth.getCurrentUser.mockResolvedValue(makeUser({ must_change_password: false }));

    renderWithProviders(
      <ChangePasswordPage />,
      createTestQueryClient({
        status: "authenticated",
        user: makeUser({ must_change_password: true }),
      }),
    );

    expect(screen.getByText(/You must change the temporary password/)).toBeInTheDocument();
    await user.type(screen.getByLabelText("Current password"), "Temp0raryPassw0rd");
    await user.type(screen.getByLabelText("New password"), "NewPassword4567");
    await user.type(screen.getByLabelText("Confirm new password"), "NewPassword4567");
    await user.click(screen.getByRole("button", { name: "Change password" }));

    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/t/alpha-tuition/tutor"),
    );
    expect(auth.changePassword).toHaveBeenCalledWith({
      current_password: "Temp0raryPassw0rd",
      password: "NewPassword4567",
      password_confirmation: "NewPassword4567",
    });
  });

  it("validates the new password locally and maps a wrong current password", async () => {
    const user = userEvent.setup();
    setLocation("/change-password");
    auth.changePassword.mockRejectedValue(
      new ApiError("Validation failed.", {
        status: 422,
        code: "VALIDATION_ERROR",
        fields: { current_password: ["The password is incorrect."] },
      }),
    );

    renderWithProviders(
      <ChangePasswordPage />,
      createTestQueryClient({ status: "authenticated", user: makeUser() }),
    );

    await user.type(screen.getByLabelText("Current password"), "wrong");
    await user.type(screen.getByLabelText("New password"), "short");
    await user.type(screen.getByLabelText("Confirm new password"), "short");
    await user.click(screen.getByRole("button", { name: "Change password" }));
    expect(
      await screen.findByText(
        "Use at least 12 characters with uppercase and lowercase letters and a number.",
      ),
    ).toBeInTheDocument();
    expect(auth.changePassword).not.toHaveBeenCalled();

    await user.clear(screen.getByLabelText("New password"));
    await user.type(screen.getByLabelText("New password"), "NewPassword4567");
    await user.clear(screen.getByLabelText("Confirm new password"));
    await user.type(screen.getByLabelText("Confirm new password"), "NewPassword4567");
    await user.click(screen.getByRole("button", { name: "Change password" }));

    expect(await screen.findByText("The current password is incorrect.")).toBeInTheDocument();
  });

  it("revalidates the session when the API reports a pending password change", async () => {
    auth.getCurrentUser.mockResolvedValue(makeUser({ must_change_password: true }));
    const client = createTestQueryClient({ status: "authenticated", user: makeUser() });
    const wrapper = ({ children }: { children: ReactNode }) => (
      <QueryClientProvider client={client}>{children}</QueryClientProvider>
    );

    renderHook(
      () => {
        useQuery({
          queryKey: queryKeys.auth.session(),
          queryFn: () => Promise.resolve(client.getQueryData(queryKeys.auth.session())),
          enabled: false,
        });
        return useQuery({
          queryKey: ["tenant", "x", "settings"],
          queryFn: () =>
            Promise.reject(new ApiError("x", { status: 403, code: "PASSWORD_CHANGE_REQUIRED" })),
        });
      },
      { wrapper },
    );

    await waitFor(() =>
      expect(client.getQueryState(queryKeys.auth.session())?.isInvalidated).toBe(true),
    );
    expect(client.getQueryData<SessionState>(queryKeys.auth.session())?.status).toBe(
      "authenticated",
    );
  });
});

describe("Module gates", () => {
  function renderGate(workspace: string, module: string, context = makeContext(["tenant_owner"])) {
    setLocation(`/t/alpha-tuition/${workspace}/${module}`, "", {
      tenantSlug: "alpha-tuition",
      workspace,
    });

    return renderWithProviders(
      <ActiveTenantProvider context={context}>
        <TenantModuleGate moduleSlug={module}>module content</TenantModuleGate>
      </ActiveTenantProvider>,
      createTestQueryClient({ status: "authenticated", user: makeUser() }),
    );
  }

  it("allows owners into settings and user management", () => {
    renderGate("owner", "settings");
    expect(screen.getByText("module content")).toBeInTheDocument();
  });

  it("does not expose owner modules under other workspaces", () => {
    renderGate("tutor", "settings", makeContext(["tenant_owner", "tutor"]));
    expect(screen.getByText("Page not found")).toBeInTheDocument();
    expect(screen.queryByText("module content")).toBeNull();
  });

  it("denies the module without its permission", () => {
    const limited = { ...makeContext(["tenant_owner"]), permissions: ["students.view" as const] };
    renderGate("owner", "tutors", limited);
    expect(screen.getByText("Access denied")).toBeInTheDocument();
  });

  it("platform pages require platform permissions, not tenant roles", () => {
    renderWithProviders(
      <ActiveTenantProvider context={makeContext(["tenant_owner"])}>
        <PlatformModuleGate moduleSlug="tenants">platform content</PlatformModuleGate>
      </ActiveTenantProvider>,
      createTestQueryClient({ status: "authenticated", user: makeUser() }),
    );

    expect(screen.getByText("Access denied")).toBeInTheDocument();
  });
});

describe("Platform tenant pages", () => {
  const adminSession = (): SessionState => ({
    status: "authenticated",
    user: makeUser({ ...PLATFORM_ADMIN_GRANTS, tenants: [] }),
  });

  it("lists tenants with status filter", async () => {
    const user = userEvent.setup();
    platform.listPlatformTenants.mockResolvedValue({ tenants: [ALPHA], pagination: pagination(1) });

    renderWithProviders(<PlatformTenantsPage />, createTestQueryClient(adminSession()));

    expect(await screen.findByRole("link", { name: "Alpha Tuition" })).toHaveAttribute(
      "href",
      `/platform-admin/tenants/${ALPHA.public_id}`,
    );
    await user.selectOptions(screen.getByLabelText("Filter by status"), "suspended");
    await waitFor(() =>
      expect(platform.listPlatformTenants).toHaveBeenLastCalledWith(
        { search: "", status: "suspended", page: 1 },
        20,
        expect.anything(),
      ),
    );
  });

  it("shows tenant metadata and aggregate counts only", async () => {
    setLocation(`/platform-admin/tenants/${ALPHA.public_id}`, "", { tenantId: ALPHA.public_id });
    platform.getPlatformTenant.mockResolvedValue({
      ...ALPHA,
      settings: { locale: "en", publication_mode: "manual", automatic_publication_enabled: false },
      active_role_counts: { tenant_owner: 1, tutor: 2, student: 1 },
    });

    renderWithProviders(<PlatformTenantDetailPage />, createTestQueryClient(adminSession()));

    expect(await screen.findByRole("heading", { name: "Alpha Tuition" })).toBeInTheDocument();
    expect(screen.getByText(/Suspending, closing or provisioning/)).toBeInTheDocument();
  });
});

describe("Guarded mutation cache", () => {
  it("skips cache writes from a mutation that started in an earlier session", () => {
    const client = createTestQueryClient();
    const wrapper = ({ children }: { children: ReactNode }) => (
      <QueryClientProvider client={client}>{children}</QueryClientProvider>
    );
    const { result } = renderHook(() => useGuardedMutationCache(), { wrapper });
    const key = ["tenant", "01KCTENANTA000000000000000", "users"];

    const stale = result.current.begin("01KCTENANTA000000000000000");
    act(() => advanceSessionGeneration());
    result.current.setIfCurrent(stale, key, ["previous user data"]);
    expect(client.getQueryData(key)).toBeUndefined();

    const current = result.current.begin("01KCTENANTA000000000000000");
    result.current.setIfCurrent(current, key, ["current data"]);
    expect(client.getQueryData(key)).toEqual(["current data"]);
  });
});
