import { act, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import {
  PlatformPermissionGate,
  TenantPermissionGate,
} from "@/features/auth/components/permission-gate";
import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { RequireAuth } from "@/features/auth/components/require-auth";
import {
  PlatformDashboardPage,
  PlatformLayout,
  PlatformModulePage,
} from "@/features/workspaces/components/platform-pages";
import { TenantLayout } from "@/features/workspaces/components/tenant-layout";
import {
  TenantDashboardPage,
  TenantEntryPage,
  TenantModulePage,
} from "@/features/workspaces/components/tenant-pages";
import { TenantWorkspaceLayout } from "@/features/workspaces/components/tenant-workspace-layout";
import { ApiError } from "@/lib/api/api-error";
import { queryKeys } from "@/lib/query-keys";
import * as authService from "@/services/auth/auth-service";
import type { SessionState } from "@/types/auth";

import {
  PLATFORM_ADMIN_GRANTS,
  TENANT_A,
  TENANT_B,
  makeContext,
  makeUser,
} from "../../helpers/auth-fixtures";
import { navigation, resetNavigation, setLocation } from "../../helpers/navigation-mock";
import {
  createTestQueryClient,
  renderWithProviders,
  resetTestLocale,
  setTestLocale,
} from "../../helpers/render";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/auth/auth-service");

const service = vi.mocked(authService);
const SECRET = "Protected content";

const authenticated = (user = makeUser()): SessionState => ({ status: "authenticated", user });

function renderTenantRoute(
  path: string,
  params: Record<string, string>,
  page: React.ReactNode,
  session: SessionState = authenticated(),
) {
  setLocation(path, "", params);
  const client = createTestQueryClient(session);

  return renderWithProviders(
    <TenantLayout>
      {params.workspace ? <TenantWorkspaceLayout>{page}</TenantWorkspaceLayout> : page}
    </TenantLayout>,
    client,
  );
}

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
});

describe("RequireAuth", () => {
  it("does not render protected content while the session is loading", () => {
    service.getCurrentUser.mockReturnValue(new Promise(() => undefined));
    setLocation("/t/alpha-tuition/tutor");

    renderWithProviders(<RequireAuth>{SECRET}</RequireAuth>);

    expect(screen.queryByText(SECRET)).toBeNull();
    expect(screen.getByRole("status")).toHaveTextContent("Checking your session...");
  });

  it("redirects guests to login with a return URL", async () => {
    service.getCurrentUser.mockRejectedValue(
      new ApiError("x", { status: 401, code: "UNAUTHENTICATED" }),
    );
    setLocation("/t/alpha-tuition/tutor", "tab=1");

    renderWithProviders(<RequireAuth>{SECRET}</RequireAuth>);

    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/login?returnTo=%2Ft%2Falpha-tuition%2Ftutor%3Ftab%3D1",
      ),
    );
    expect(screen.queryByText(SECRET)).toBeNull();
    expect(navigation.router.replace).toHaveBeenCalledTimes(1);
  });

  it("marks expired sessions in the login redirect", async () => {
    setLocation("/workspaces");
    renderWithProviders(
      <RequireAuth>{SECRET}</RequireAuth>,
      createTestQueryClient({ status: "unauthenticated", reason: "expired" }),
    );

    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/login?returnTo=%2Fworkspaces&reason=expired",
      ),
    );
  });

  it("does not keep a return URL after an explicit sign-out", async () => {
    setLocation("/t/alpha-tuition/owner");
    renderWithProviders(
      <RequireAuth>{SECRET}</RequireAuth>,
      createTestQueryClient({ status: "unauthenticated", reason: "signed_out" }),
    );

    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/login?reason=signed_out"),
    );
  });

  it("shows a retryable error on network failure without redirecting", async () => {
    service.getCurrentUser.mockRejectedValueOnce(new ApiError("x", { code: "NETWORK_ERROR" }));
    service.getCurrentUser.mockResolvedValueOnce(makeUser());
    const user = userEvent.setup();

    renderWithProviders(<RequireAuth>{SECRET}</RequireAuth>);

    expect(await screen.findByText("Unable to verify access")).toBeInTheDocument();
    expect(navigation.router.replace).not.toHaveBeenCalled();

    await user.click(screen.getByRole("button", { name: "Try again" }));

    expect(await screen.findByText(SECRET)).toBeInTheDocument();
  });

  it("renders protected content for an authenticated session", () => {
    renderWithProviders(
      <RequireAuth>{SECRET}</RequireAuth>,
      createTestQueryClient(authenticated()),
    );

    expect(screen.getByText(SECRET)).toBeInTheDocument();
  });
});

describe("Tenant access", () => {
  it("validates the tenant with the backend before rendering", async () => {
    let resolve: (value: ReturnType<typeof makeContext>) => void = () => undefined;
    service.getTenantContext.mockReturnValue(new Promise((r) => (resolve = r)));

    renderTenantRoute("/t/alpha-tuition", { tenantSlug: "alpha-tuition" }, SECRET);

    expect(screen.queryByText(SECRET)).toBeNull();
    expect(screen.getByRole("status")).toHaveTextContent("Verifying workspace access...");
    expect(service.getTenantContext).toHaveBeenCalledWith("alpha-tuition", expect.anything());

    await act(async () => resolve(makeContext(["tutor"])));

    expect(await screen.findByText(SECRET)).toBeInTheDocument();
  });

  it("shows the unavailable state for inaccessible or suspended tenants (404)", async () => {
    service.getTenantContext.mockRejectedValue(
      new ApiError("x", { status: 404, code: "NOT_FOUND" }),
    );

    renderTenantRoute("/t/other", { tenantSlug: "other" }, SECRET);

    expect(await screen.findByText("Workspace unavailable")).toBeInTheDocument();
    expect(screen.queryByText(SECRET)).toBeNull();
  });

  it("fails closed for malformed tenant slugs without calling the backend", async () => {
    renderTenantRoute("/t/Bad_Slug", { tenantSlug: "Bad_Slug" }, SECRET);

    expect(await screen.findByText("Workspace unavailable")).toBeInTheDocument();
    expect(service.getTenantContext).not.toHaveBeenCalled();
  });

  it("shows access denied for forbidden tenants (403) without logging out", async () => {
    service.getTenantContext.mockRejectedValue(
      new ApiError("x", { status: 403, code: "FORBIDDEN" }),
    );

    const { client } = renderTenantRoute(
      "/t/alpha-tuition",
      { tenantSlug: "alpha-tuition" },
      SECRET,
    );

    expect(await screen.findByText("Access denied")).toBeInTheDocument();
    expect(client.getQueryData<SessionState>(queryKeys.auth.session())?.status).toBe(
      "authenticated",
    );
  });

  it("ends the session when the tenant context request is unauthenticated (401)", async () => {
    service.getTenantContext.mockRejectedValue(
      new ApiError("x", { status: 401, code: "UNAUTHENTICATED" }),
    );

    renderTenantRoute("/t/alpha-tuition", { tenantSlug: "alpha-tuition" }, SECRET);

    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/login?returnTo=%2Ft%2Falpha-tuition&reason=expired",
      ),
    );
  });

  it("platform administrators get no tenant access without a membership", async () => {
    service.getTenantContext.mockRejectedValue(
      new ApiError("x", { status: 404, code: "NOT_FOUND" }),
    );

    renderTenantRoute(
      "/t/alpha-tuition/owner",
      { tenantSlug: "alpha-tuition", workspace: "owner" },
      <TenantDashboardPage />,
      authenticated(makeUser({ ...PLATFORM_ADMIN_GRANTS, tenants: [] })),
    );

    expect(await screen.findByText("Workspace unavailable")).toBeInTheDocument();
    expect(screen.queryByText("Tuition business dashboard")).toBeNull();
  });
});

describe("Role workspaces", () => {
  it("redirects the tenant entry to the default role workspace", async () => {
    service.getTenantContext.mockResolvedValue(makeContext(["student", "tutor"]));

    renderTenantRoute("/t/alpha-tuition", { tenantSlug: "alpha-tuition" }, <TenantEntryPage />);

    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/t/alpha-tuition/tutor"),
    );
  });

  it("denies access when the user has no tenant role", async () => {
    service.getTenantContext.mockResolvedValue(makeContext([]));

    renderTenantRoute("/t/alpha-tuition", { tenantSlug: "alpha-tuition" }, <TenantEntryPage />);

    expect(await screen.findByText("Access denied")).toBeInTheDocument();
  });

  it("blocks direct navigation to an unauthorized role dashboard", async () => {
    service.getTenantContext.mockResolvedValue(makeContext(["student"]));

    renderTenantRoute(
      "/t/alpha-tuition/owner",
      { tenantSlug: "alpha-tuition", workspace: "owner" },
      <TenantDashboardPage />,
    );

    expect(await screen.findByText("Access denied")).toBeInTheDocument();
    expect(screen.queryByText("Tuition business dashboard")).toBeNull();
  });

  it("rejects unknown workspace segments", async () => {
    service.getTenantContext.mockResolvedValue(makeContext(["tenant_owner"]));

    renderTenantRoute(
      "/t/alpha-tuition/admin",
      { tenantSlug: "alpha-tuition", workspace: "admin" },
      <TenantDashboardPage />,
    );

    expect(await screen.findByText("Page not found")).toBeInTheDocument();
  });

  it("renders the owner dashboard with permission-based navigation", async () => {
    service.getTenantContext.mockResolvedValue(makeContext(["tenant_owner"]));

    renderTenantRoute(
      "/t/alpha-tuition/owner",
      { tenantSlug: "alpha-tuition", workspace: "owner" },
      <TenantDashboardPage />,
    );

    expect(
      await screen.findByRole("heading", { name: "Tuition business dashboard" }),
    ).toBeInTheDocument();
    const nav = screen.getAllByRole("navigation", { name: "Owner workspace" })[0];
    expect(nav).toHaveTextContent("Tutors and staff");
    expect(nav).toHaveTextContent("Settings");
    expect(nav).toHaveTextContent("AI usage");
    // No fabricated business data on the dashboard.
    expect(screen.queryByText(/\d+ students/i)).toBeNull();
  });

  it("renders the tutor dashboard without owner-only navigation", async () => {
    service.getTenantContext.mockResolvedValue(makeContext(["tutor"]));

    renderTenantRoute(
      "/t/alpha-tuition/tutor",
      { tenantSlug: "alpha-tuition", workspace: "tutor" },
      <TenantDashboardPage />,
    );

    expect(await screen.findByRole("heading", { name: "Tutor dashboard" })).toBeInTheDocument();
    const nav = screen.getAllByRole("navigation", { name: "Tutor workspace" })[0];
    expect(nav).toHaveTextContent("Marking review");
    expect(nav).not.toHaveTextContent("Settings");
    expect(nav).not.toHaveTextContent("Tutors and staff");
  });

  it("renders the student dashboard with student navigation only", async () => {
    service.getTenantContext.mockResolvedValue(makeContext(["student"]));

    renderTenantRoute(
      "/t/alpha-tuition/student",
      { tenantSlug: "alpha-tuition", workspace: "student" },
      <TenantDashboardPage />,
    );

    expect(await screen.findByRole("heading", { name: "Student dashboard" })).toBeInTheDocument();
    const nav = screen.getAllByRole("navigation", { name: "Student workspace" })[0];
    expect(nav).toHaveTextContent("My examinations");
    expect(nav).toHaveTextContent("Submissions");
    expect(nav).toHaveTextContent("My results");
    expect(nav).toHaveTextContent("My reports");
    expect(nav).not.toHaveTextContent("Students");
  });

  it("lets users with multiple roles switch between authorized workspaces", async () => {
    service.getTenantContext.mockResolvedValue(makeContext(["tutor", "student"]));

    renderTenantRoute(
      "/t/alpha-tuition/tutor",
      { tenantSlug: "alpha-tuition", workspace: "tutor" },
      <TenantDashboardPage />,
    );

    const roles = (await screen.findAllByRole("navigation", { name: "Your roles" }))[0];
    expect(roles).toHaveTextContent("Tutor workspace");
    expect(roles).toHaveTextContent("Student workspace");
    expect(roles).not.toHaveTextContent("Owner workspace");
  });

  it("denies a module page when the permission is missing", async () => {
    service.getTenantContext.mockResolvedValue({
      ...makeContext(["tutor"]),
      permissions: ["students.view"],
    });

    renderTenantRoute(
      "/t/alpha-tuition/tutor/results",
      { tenantSlug: "alpha-tuition", workspace: "tutor", module: "results" },
      <TenantModulePage />,
    );

    expect(await screen.findByText("Access denied")).toBeInTheDocument();
  });

  it("shows an upcoming-module placeholder for permitted modules", async () => {
    service.getTenantContext.mockResolvedValue(makeContext(["tutor"]));

    renderTenantRoute(
      "/t/alpha-tuition/tutor/results",
      { tenantSlug: "alpha-tuition", workspace: "tutor", module: "results" },
      <TenantModulePage />,
    );

    expect(await screen.findByText("Results is coming soon")).toBeInTheDocument();
  });

  it("renders the dashboard in Sinhala", async () => {
    setTestLocale("si");
    service.getTenantContext.mockResolvedValue(makeContext(["student"]));

    renderTenantRoute(
      "/t/alpha-tuition/student",
      { tenantSlug: "alpha-tuition", workspace: "student" },
      <TenantDashboardPage />,
    );

    expect(await screen.findByRole("heading", { name: "සිසු ප්‍රධාන පුවරුව" })).toBeInTheDocument();
    resetTestLocale();
  });
});

describe("Tenant switching", () => {
  it("clears other tenants' cached data and revalidates the new tenant", async () => {
    service.getTenantContext.mockImplementation(async (slug) =>
      makeContext(["tutor"], slug === TENANT_B.slug ? TENANT_B : TENANT_A),
    );
    setLocation("/t/alpha-tuition/tutor", "", { tenantSlug: "alpha-tuition", workspace: "tutor" });
    const client = createTestQueryClient(
      authenticated(makeUser({ tenants: [TENANT_A, TENANT_B] })),
    );
    const view = renderWithProviders(
      <TenantLayout>
        <TenantWorkspaceLayout>
          <TenantDashboardPage />
        </TenantWorkspaceLayout>
      </TenantLayout>,
      client,
    );

    await screen.findByRole("heading", { name: "Tutor dashboard" });
    client.setQueryData(["tenant", TENANT_A.public_id, "students"], ["alpha student"]);

    setLocation("/t/beta-academy/tutor", "", { tenantSlug: "beta-academy", workspace: "tutor" });
    view.rerender(
      <TenantLayout>
        <TenantWorkspaceLayout>
          <TenantDashboardPage />
        </TenantWorkspaceLayout>
      </TenantLayout>,
    );

    await waitFor(() => expect(screen.getAllByText("Beta Academy").length).toBeGreaterThan(0));
    await waitFor(() =>
      expect(client.getQueryData(["tenant", TENANT_A.public_id, "students"])).toBeUndefined(),
    );
    expect(service.getTenantContext).toHaveBeenCalledWith("beta-academy", expect.anything());
    expect(
      client.getQueryData(queryKeys.auth.tenantContext(makeUser().public_id, TENANT_A.slug)),
    ).toBeUndefined();
  });
});

describe("Platform workspace", () => {
  function renderPlatform(page: React.ReactNode, user = makeUser(PLATFORM_ADMIN_GRANTS)) {
    return renderWithProviders(
      <PlatformLayout>{page}</PlatformLayout>,
      createTestQueryClient(authenticated(user)),
    );
  }

  it("renders the platform dashboard for platform administrators", () => {
    setLocation("/platform-admin");
    renderPlatform(<PlatformDashboardPage />);

    expect(screen.getByRole("heading", { name: "Platform dashboard" })).toBeInTheDocument();
    expect(
      screen.getByText(/Platform administration does not grant access to tuition business data/),
    ).toBeInTheDocument();
  });

  it("denies tenant users access to the platform workspace", () => {
    setLocation("/platform-admin");
    renderPlatform(<PlatformDashboardPage />, makeUser());

    expect(screen.getByText("Access denied")).toBeInTheDocument();
    expect(screen.queryByText("Platform dashboard")).toBeNull();
  });

  it("checks platform permissions for module pages", () => {
    setLocation("/platform-admin/tenants", "", { module: "tenants" });
    renderPlatform(
      <PlatformModulePage />,
      makeUser({
        platform_roles: ["platform_admin"],
        platform_permissions: ["platform.usage.view"],
      }),
    );

    expect(screen.getByText("Access denied")).toBeInTheDocument();
  });
});

describe("Permission gates", () => {
  it("render tenant content only for granted tenant permissions", () => {
    renderWithProviders(
      <ActiveTenantProvider context={makeContext(["tutor"])}>
        <p>
          <TenantPermissionGate permission="students.view">can view students</TenantPermissionGate>
        </p>
        <p>
          <TenantPermissionGate permission="tenant.settings.manage" fallback="no settings">
            can manage settings
          </TenantPermissionGate>
        </p>
      </ActiveTenantProvider>,
      createTestQueryClient(authenticated()),
    );

    expect(screen.getByText("can view students")).toBeInTheDocument();
    expect(screen.getByText("no settings")).toBeInTheDocument();
  });

  it("deny tenant permissions without a tenant context", () => {
    renderWithProviders(
      <TenantPermissionGate permission="students.view" fallback="denied">
        allowed
      </TenantPermissionGate>,
      createTestQueryClient(authenticated(makeUser(PLATFORM_ADMIN_GRANTS))),
    );

    expect(screen.getByText("denied")).toBeInTheDocument();
  });

  it("render platform content only for platform permissions", () => {
    renderWithProviders(
      <ActiveTenantProvider context={makeContext(["tenant_owner"])}>
        <PlatformPermissionGate permission="platform.tenants.view" fallback="denied">
          allowed
        </PlatformPermissionGate>
      </ActiveTenantProvider>,
      createTestQueryClient(authenticated()),
    );

    expect(screen.getByText("denied")).toBeInTheDocument();
  });
});
