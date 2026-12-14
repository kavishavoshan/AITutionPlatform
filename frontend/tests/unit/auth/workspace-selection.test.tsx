import { act, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { SignOutButton } from "@/features/auth/components/user-menu";
import { WorkspaceSelectionPage } from "@/features/workspaces/components/workspace-selection-page";
import { ApiError } from "@/lib/api/api-error";
import { queryKeys } from "@/lib/query-keys";
import * as authService from "@/services/auth/auth-service";
import type { SessionState } from "@/types/auth";

import { PLATFORM_ADMIN_GRANTS, TENANT_A, TENANT_B, makeUser } from "../../helpers/auth-fixtures";
import { navigation, resetNavigation, setLocation } from "../../helpers/navigation-mock";
import { createTestQueryClient, renderWithProviders, resetTestLocale } from "../../helpers/render";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/auth/auth-service");
vi.mock("sonner", () => ({ toast: { error: vi.fn(), success: vi.fn() } }));

const service = vi.mocked(authService);

function renderSelection(user = makeUser()) {
  setLocation("/workspaces");
  return renderWithProviders(
    <WorkspaceSelectionPage />,
    createTestQueryClient({ status: "authenticated", user }),
  );
}

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
});

describe("Workspace selection", () => {
  it("lists every accessible tenant from the backend", async () => {
    service.getAvailableTenants.mockResolvedValue([TENANT_A, TENANT_B]);

    renderSelection(makeUser({ tenants: [TENANT_A, TENANT_B] }));

    const list = await screen.findByRole("list", { name: "Available workspaces" });
    expect(list).toHaveTextContent("Alpha Tuition");
    expect(list).toHaveTextContent("Beta Academy");
    expect(screen.getByRole("link", { name: /Beta Academy/ })).toHaveAttribute(
      "href",
      "/t/beta-academy",
    );
    expect(navigation.router.replace).not.toHaveBeenCalled();
  });

  it("selects the only accessible tenant automatically", async () => {
    service.getAvailableTenants.mockResolvedValue([TENANT_A]);

    renderSelection();

    await waitFor(() => expect(navigation.router.replace).toHaveBeenCalledWith("/t/alpha-tuition"));
  });

  it("offers both platform and tenant workspaces to platform administrators", async () => {
    service.getAvailableTenants.mockResolvedValue([TENANT_A]);

    renderSelection(makeUser({ ...PLATFORM_ADMIN_GRANTS, tenants: [TENANT_A] }));

    const list = await screen.findByRole("list", { name: "Available workspaces" });
    expect(list).toHaveTextContent("Platform administration");
    expect(list).toHaveTextContent("Alpha Tuition");
    expect(navigation.router.replace).not.toHaveBeenCalled();
  });

  it("handles users without accessible tenants", async () => {
    service.getAvailableTenants.mockResolvedValue([]);

    renderSelection(makeUser({ tenants: [] }));

    expect(await screen.findByText("No workspace available")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Log out" })).toBeInTheDocument();
  });

  it("shows a retryable error when tenants cannot be loaded", async () => {
    service.getAvailableTenants.mockRejectedValueOnce(new ApiError("x", { code: "NETWORK_ERROR" }));
    service.getAvailableTenants.mockResolvedValueOnce([TENANT_A, TENANT_B]);
    const user = userEvent.setup();

    renderSelection();

    await user.click(await screen.findByRole("button", { name: "Try again" }));

    expect(await screen.findByText("Beta Academy")).toBeInTheDocument();
  });
});

describe("Sign-out control", () => {
  it("signs out through the backend and ends the session", async () => {
    service.logout.mockResolvedValue();
    const user = userEvent.setup();
    const { client } = renderWithProviders(
      <SignOutButton />,
      createTestQueryClient({ status: "authenticated", user: makeUser() }),
    );

    await user.click(screen.getByRole("button", { name: "Log out" }));

    await waitFor(() =>
      expect(client.getQueryData<SessionState>(queryKeys.auth.session())).toEqual({
        status: "unauthenticated",
        reason: "signed_out",
      }),
    );
  });

  it("reports logout failures honestly and keeps the session", async () => {
    const { toast } = await import("sonner");
    service.logout.mockRejectedValue(new ApiError("x", { code: "NETWORK_ERROR" }));
    const user = userEvent.setup();
    const { client } = renderWithProviders(
      <SignOutButton />,
      createTestQueryClient({ status: "authenticated", user: makeUser() }),
    );

    await user.click(screen.getByRole("button", { name: "Log out" }));

    await waitFor(() =>
      expect(toast.error).toHaveBeenCalledWith("Sign-out failed", {
        description: "The server could not be reached. You are still signed in. Please try again.",
      }),
    );
    expect(client.getQueryData<SessionState>(queryKeys.auth.session())?.status).toBe(
      "authenticated",
    );
  });
});

describe("Cache isolation between users", () => {
  it("clears private data when a different user becomes authenticated", async () => {
    const first = makeUser();
    const second = makeUser({ public_id: "01KCDSER000000000000000002", name: "Kamala Silva" });
    const client = createTestQueryClient({ status: "authenticated", user: first });

    renderWithProviders(<p>app</p>, client);
    client.setQueryData(queryKeys.auth.tenants(first.public_id), [TENANT_A]);
    client.setQueryData(["tenant", TENANT_A.public_id, "students"], ["first user data"]);

    // e.g. another tab signed out and signed in as a different user, detected by revalidation.
    await act(async () => {
      client.setQueryData(queryKeys.auth.session(), { status: "authenticated", user: second });
    });

    await waitFor(() =>
      expect(client.getQueryData(["tenant", TENANT_A.public_id, "students"])).toBeUndefined(),
    );
    expect(client.getQueryData(queryKeys.auth.tenants(first.public_id))).toBeUndefined();
  });

  it("clears private data when revalidation finds the session gone", async () => {
    const client = createTestQueryClient({ status: "authenticated", user: makeUser() });

    renderWithProviders(<p>app</p>, client);
    client.setQueryData(["tenant", TENANT_A.public_id, "students"], ["data"]);

    await act(async () => {
      client.setQueryData(queryKeys.auth.session(), { status: "unauthenticated", reason: null });
    });

    await waitFor(() =>
      expect(client.getQueryData(["tenant", TENANT_A.public_id, "students"])).toBeUndefined(),
    );
  });

  it("keeps private data when the same user refreshes", async () => {
    const client = createTestQueryClient({ status: "authenticated", user: makeUser() });

    renderWithProviders(<p>app</p>, client);
    client.setQueryData(["tenant", TENANT_A.public_id, "students"], ["data"]);

    await act(async () => {
      client.setQueryData(queryKeys.auth.session(), {
        status: "authenticated",
        user: makeUser({ name: "Renamed" }),
      });
    });

    expect(client.getQueryData(["tenant", TENANT_A.public_id, "students"])).toEqual(["data"]);
  });
});
