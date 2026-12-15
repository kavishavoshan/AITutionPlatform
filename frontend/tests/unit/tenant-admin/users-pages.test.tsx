import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { TenantUserDetailPage } from "@/features/tenant-admin/components/tenant-user-detail-page";
import { TenantUsersPage } from "@/features/tenant-admin/components/tenant-users-page";
import { ApiError } from "@/lib/api/api-error";
import { queryKeys } from "@/lib/query-keys";
import * as usersService from "@/services/tenant/users-service";
import type { TenantContext } from "@/types/auth";
import type { TenantUser } from "@/types/tenant-admin";

import { TENANT_A, TENANT_B, makeContext, makeUser } from "../../helpers/auth-fixtures";
import { resetNavigation, setLocation } from "../../helpers/navigation-mock";
import {
  createTestQueryClient,
  renderWithProviders,
  resetTestLocale,
  setTestLocale,
} from "../../helpers/render";
import { makeTenantUser, pagination } from "../../helpers/tenant-admin-fixtures";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/tenant/users-service");
vi.mock("sonner", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

const service = vi.mocked(usersService);

function page(users: TenantUser[], total = users.length, current = 1) {
  return { users, pagination: pagination(total, current) };
}

function renderWithContext(
  ui: React.ReactElement,
  context: TenantContext = makeContext(["tenant_owner"]),
) {
  return renderWithProviders(
    <ActiveTenantProvider context={context}>{ui}</ActiveTenantProvider>,
    createTestQueryClient({ status: "authenticated", user: makeUser() }),
  );
}

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
});

afterEach(() => {
  vi.useRealTimers();
});

describe("Tenant users list", () => {
  it("lists users with roles and status", async () => {
    service.listTenantUsers.mockResolvedValue(
      page([
        makeTenantUser({ name: "Nimal Perera", roles: ["tenant_owner", "tutor"] }),
        makeTenantUser({ name: "Kamala Silva", membership_status: "disabled" }),
      ]),
    );

    renderWithContext(<TenantUsersPage />);

    const table = await screen.findByRole("table");
    expect(within(table).getByRole("link", { name: "Nimal Perera" })).toHaveAttribute(
      "href",
      expect.stringMatching(/^\/t\/alpha-tuition\/owner\/tutors\/01KC/),
    );
    expect(within(table).getAllByText("Owner").length).toBeGreaterThan(0);
    expect(within(table).getByText("Disabled")).toBeInTheDocument();
  });

  it("debounces search and resets to the first page", async () => {
    const user = userEvent.setup();
    service.listTenantUsers.mockResolvedValue(page([makeTenantUser()], 45));

    renderWithContext(<TenantUsersPage />);
    await screen.findByRole("table");

    await user.click(screen.getByRole("button", { name: "Next page" }));
    await waitFor(() =>
      expect(service.listTenantUsers).toHaveBeenLastCalledWith(
        "alpha-tuition",
        expect.objectContaining({ page: 2 }),
        20,
        expect.anything(),
      ),
    );

    await user.type(screen.getByRole("searchbox"), "nim");

    await waitFor(() =>
      expect(service.listTenantUsers).toHaveBeenLastCalledWith(
        "alpha-tuition",
        { search: "nim", role: "all", status: "all", page: 1 },
        20,
        expect.anything(),
      ),
    );
    // One request for the debounced value, not one per keystroke.
    expect(
      service.listTenantUsers.mock.calls.filter(([, filters]) => filters.search === "n"),
    ).toHaveLength(0);
  });

  it("filters by role and status", async () => {
    const user = userEvent.setup();
    service.listTenantUsers.mockResolvedValue(page([makeTenantUser()]));

    renderWithContext(<TenantUsersPage />);
    await screen.findByRole("table");

    await user.selectOptions(screen.getByLabelText("Filter by role"), "tutor");
    await user.selectOptions(screen.getByLabelText("Filter by status"), "disabled");

    await waitFor(() =>
      expect(service.listTenantUsers).toHaveBeenLastCalledWith(
        "alpha-tuition",
        { search: "", role: "tutor", status: "disabled", page: 1 },
        20,
        expect.anything(),
      ),
    );
  });

  it("shows empty and filtered-empty states", async () => {
    const user = userEvent.setup();
    service.listTenantUsers.mockResolvedValue(page([]));

    renderWithContext(<TenantUsersPage />);

    expect(await screen.findByText("No users yet")).toBeInTheDocument();

    await user.selectOptions(screen.getByLabelText("Filter by role"), "tutor");
    expect(await screen.findByText("No matching users")).toBeInTheDocument();
  });

  it("shows a retryable error state", async () => {
    const user = userEvent.setup();
    service.listTenantUsers
      .mockRejectedValueOnce(new ApiError("x", { status: 500, code: "INTERNAL_SERVER_ERROR" }))
      .mockResolvedValue(page([makeTenantUser({ name: "Recovered" })]));

    renderWithContext(<TenantUsersPage />);

    await user.click(await screen.findByRole("button", { name: "Try again" }));
    expect(await screen.findByRole("link", { name: "Recovered" })).toBeInTheDocument();
  });

  it("hides account creation without the manage permission", async () => {
    service.listTenantUsers.mockResolvedValue(page([makeTenantUser()]));
    const viewOnly = {
      ...makeContext(["tenant_owner"]),
      permissions: ["tenant.users.view" as const],
    };

    renderWithContext(<TenantUsersPage />, viewOnly);
    await screen.findByRole("table");

    expect(screen.queryByRole("button", { name: "Add user" })).toBeNull();
  });

  it("keeps each tenant's user list in its own cache entry", async () => {
    service.listTenantUsers.mockImplementation(async (slug) =>
      page([makeTenantUser({ name: slug === TENANT_A.slug ? "Alpha person" : "Beta person" })]),
    );

    const view = renderWithContext(<TenantUsersPage />);
    await screen.findByRole("link", { name: "Alpha person" });

    const alphaKey = queryKeys.tenantResourceList(TENANT_A.public_id, "users", {
      search: "",
      role: "all",
      status: "all",
      page: 1,
    });
    expect(view.client.getQueryData(alphaKey)).toBeDefined();
    expect(
      view.client.getQueryCache().findAll({ queryKey: ["tenant", TENANT_B.public_id] }),
    ).toHaveLength(0);
  });

  it("renders in Sinhala", async () => {
    setTestLocale("si");
    service.listTenantUsers.mockResolvedValue(page([makeTenantUser()]));

    renderWithContext(<TenantUsersPage />);

    expect(await screen.findByRole("heading", { name: "ගුරුවරුන් සහ කාර්ය මණ්ඩලය" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "පරිශීලකයෙකු එක් කරන්න" })).toBeInTheDocument();
  });
});

describe("Create user dialog", () => {
  it("validates input and shows the temporary password once", async () => {
    const user = userEvent.setup();
    service.listTenantUsers.mockResolvedValue(page([]));
    service.createTenantUser.mockResolvedValue({
      user: makeTenantUser({ name: "Nimal Perera" }),
      temporary_password: "Temp0raryPassw0rd!",
    });

    renderWithContext(<TenantUsersPage />);
    await user.click(await screen.findByRole("button", { name: "Add user" }));

    const dialog = await screen.findByRole("dialog");
    await user.click(within(dialog).getByRole("button", { name: "Create account" }));
    expect(await within(dialog).findByText("Enter a name.")).toBeInTheDocument();
    expect(service.createTenantUser).not.toHaveBeenCalled();

    await user.type(within(dialog).getByLabelText("Name"), "Nimal Perera");
    await user.type(within(dialog).getByLabelText("Email address"), "nimal@example.test");
    expect(within(dialog).getByLabelText("Role")).toHaveDisplayValue("Tutor");
    expect(within(dialog).queryByRole("option", { name: "Student" })).toBeNull();
    await user.click(within(dialog).getByRole("button", { name: "Create account" }));

    expect(await within(dialog).findByTestId("temporary-password")).toHaveTextContent(
      "Temp0raryPassw0rd!",
    );
    expect(service.createTenantUser).toHaveBeenCalledWith("alpha-tuition", {
      name: "Nimal Perera",
      email: "nimal@example.test",
      role: "tutor",
      contact_phone: "",
      bio: "",
    });

    await user.click(within(dialog).getByRole("button", { name: "Done" }));
    await waitFor(() => expect(screen.queryByText("Temp0raryPassw0rd!")).toBeNull());
  });

  it("explains that existing accounts cannot be claimed", async () => {
    const user = userEvent.setup();
    service.listTenantUsers.mockResolvedValue(page([]));
    service.createTenantUser.mockRejectedValue(
      new ApiError("exists", { status: 409, code: "ACCOUNT_EXISTS" }),
    );

    renderWithContext(<TenantUsersPage />);
    await user.click(await screen.findByRole("button", { name: "Add user" }));
    const dialog = await screen.findByRole("dialog");
    await user.type(within(dialog).getByLabelText("Name"), "Someone");
    await user.type(within(dialog).getByLabelText("Email address"), "someone@example.test");
    await user.click(within(dialog).getByRole("button", { name: "Create account" }));

    expect(
      await within(dialog).findByText(/An account with this email address already exists/),
    ).toBeInTheDocument();
    expect(within(dialog).queryByTestId("temporary-password")).toBeNull();
  });
});

describe("Tenant user detail", () => {
  function renderDetail(user: TenantUser) {
    setLocation(`/t/alpha-tuition/owner/tutors/${user.membership_public_id}`, "", {
      tenantSlug: "alpha-tuition",
      workspace: "owner",
      membershipId: user.membership_public_id,
    });
    service.getTenantUser.mockResolvedValue(user);

    return renderWithContext(<TenantUserDetailPage />);
  }

  it("sends student memberships to the student module instead of offering staff actions", async () => {
    renderDetail(
      makeTenantUser({ name: "Student Nimal", roles: ["student"], tutor_profile: null }),
    );

    expect(
      await screen.findByText("Student accounts are managed from the Students page."),
    ).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Students" })).toHaveAttribute(
      "href",
      "/t/alpha-tuition/owner/students",
    );
    expect(screen.queryByRole("button", { name: /disable/i })).not.toBeInTheDocument();
    expect(screen.queryByRole("checkbox")).not.toBeInTheDocument();
  });

  it("confirms before disabling access and sends the reason", async () => {
    const actor = userEvent.setup();
    const target = makeTenantUser({ name: "Kamala Silva" });
    service.setTenantMembershipEnabled.mockResolvedValue({
      ...target,
      membership_status: "disabled",
    });

    renderDetail(target);

    await actor.click(await screen.findByRole("button", { name: "Disable access" }));
    const dialog = await screen.findByRole("dialog");
    expect(
      within(dialog).getByText(/Kamala Silva will immediately lose access/),
    ).toBeInTheDocument();
    expect(service.setTenantMembershipEnabled).not.toHaveBeenCalled();

    await actor.type(within(dialog).getByLabelText("Reason (optional)"), "Left the institute");
    await actor.click(within(dialog).getByRole("button", { name: "Disable access" }));

    await waitFor(() =>
      expect(service.setTenantMembershipEnabled).toHaveBeenCalledWith(
        "alpha-tuition",
        target.membership_public_id,
        false,
        "Left the institute",
      ),
    );
  });

  it("cancelling a confirmation performs no action", async () => {
    const actor = userEvent.setup();
    renderDetail(makeTenantUser());

    await actor.click(await screen.findByRole("button", { name: "Give Owner role" }));
    await actor.click(
      within(await screen.findByRole("dialog")).getByRole("button", { name: "Cancel" }),
    );

    expect(service.setTenantUserRole).not.toHaveBeenCalled();
  });

  it("assigns a role after confirmation and shows backend rule errors", async () => {
    const actor = userEvent.setup();
    const target = makeTenantUser({ roles: ["tenant_owner", "tutor"] });
    service.setTenantUserRole.mockRejectedValue(
      new ApiError("last", { status: 409, code: "LAST_OWNER" }),
    );

    renderDetail(target);

    await actor.click(await screen.findByRole("button", { name: "Remove Owner role" }));
    await actor.click(
      within(await screen.findByRole("dialog")).getByRole("button", { name: "Remove role" }),
    );

    expect(
      await screen.findByText("The last active owner cannot be removed or disabled."),
    ).toBeInTheDocument();
    expect(service.setTenantUserRole).toHaveBeenCalledWith(
      "alpha-tuition",
      target.membership_public_id,
      "tenant_owner",
      false,
    );
  });

  it("prevents self-demotion and self-disabling in the interface", async () => {
    renderDetail(makeTenantUser({ is_current_user: true, roles: ["tenant_owner"] }));

    expect(await screen.findByRole("button", { name: "Remove Owner role" })).toBeDisabled();
    expect(screen.queryByRole("button", { name: "Disable access" })).toBeNull();
    expect(screen.getAllByText("You cannot disable your own membership.").length).toBeGreaterThan(
      0,
    );
  });

  it("edits the tenant-scoped tutor profile", async () => {
    const actor = userEvent.setup();
    const target = makeTenantUser({ name: "Nimal" });
    service.updateTutorProfile.mockResolvedValue({ ...target, name: "Mr. Perera" });

    renderDetail(target);

    const name = await screen.findByLabelText("Display name");
    await actor.clear(name);
    await actor.type(name, "Mr. Perera");
    await actor.click(screen.getByRole("button", { name: "Save changes" }));

    await waitFor(() =>
      expect(service.updateTutorProfile).toHaveBeenCalledWith(
        "alpha-tuition",
        target.membership_public_id,
        { display_name: "Mr. Perera", contact_phone: "", bio: "" },
      ),
    );
  });

  it("shows not found for malformed identifiers without calling the API", async () => {
    setLocation("/t/alpha-tuition/owner/tutors/not-an-id", "", {
      tenantSlug: "alpha-tuition",
      workspace: "owner",
      membershipId: "not-an-id",
    });

    renderWithContext(<TenantUserDetailPage />);

    expect(await screen.findByText("Page not found")).toBeInTheDocument();
    expect(service.getTenantUser).not.toHaveBeenCalled();
  });

  it("shows not found when the backend reports another tenant's member (404)", async () => {
    const target = makeTenantUser();
    setLocation(`/t/alpha-tuition/owner/tutors/${target.membership_public_id}`, "", {
      tenantSlug: "alpha-tuition",
      workspace: "owner",
      membershipId: target.membership_public_id,
    });
    service.getTenantUser.mockRejectedValue(new ApiError("x", { status: 404, code: "NOT_FOUND" }));

    renderWithContext(<TenantUserDetailPage />);

    expect(await screen.findByText("Page not found")).toBeInTheDocument();
  });
});
