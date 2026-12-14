import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { TenantSettingsPage } from "@/features/tenant-admin/components/tenant-settings-page";
import { ApiError } from "@/lib/api/api-error";
import * as settingsService from "@/services/tenant/settings-service";
import type { TenantContext } from "@/types/auth";

import { makeContext, makeUser } from "../../helpers/auth-fixtures";
import { resetNavigation } from "../../helpers/navigation-mock";
import {
  createTestQueryClient,
  renderWithProviders,
  resetTestLocale,
  setTestLocale,
} from "../../helpers/render";
import { makeSettings } from "../../helpers/tenant-admin-fixtures";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/tenant/settings-service");
vi.mock("sonner", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

const service = vi.mocked(settingsService);

function renderSettings(context: TenantContext = makeContext(["tenant_owner"])) {
  return renderWithProviders(
    <ActiveTenantProvider context={context}>
      <TenantSettingsPage />
    </ActiveTenantProvider>,
    createTestQueryClient({ status: "authenticated", user: makeUser() }),
  );
}

function section(name: string) {
  const heading = screen.getByRole("heading", { name });
  const card = heading.closest("[data-slot=card]");
  if (!(card instanceof HTMLElement)) throw new Error(`Section ${name} not found`);
  return within(card);
}

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
});

describe("Tenant settings page", () => {
  it("shows a loading state, then the settings", async () => {
    service.getTenantSettings.mockResolvedValue(makeSettings());

    renderSettings();

    expect(screen.getByRole("status")).toHaveTextContent("Loading settings...");
    expect(await screen.findByDisplayValue("Alpha Tuition")).toBeInTheDocument();
    expect(screen.getByText("alpha-tuition")).toBeInTheDocument();
    expect(service.getTenantSettings).toHaveBeenCalledWith("alpha-tuition", expect.anything());
  });

  it("saves only the edited section", async () => {
    const user = userEvent.setup();
    service.getTenantSettings.mockResolvedValue(makeSettings());
    service.updateTenantSettings.mockImplementation(async (_slug, update) =>
      makeSettings({
        branding: { primary_color: "#1d4ed8", tagline: update.branding?.tagline ?? null },
      }),
    );

    renderSettings();
    await screen.findByDisplayValue("Alpha Tuition");

    const branding = section("Branding");
    await user.type(branding.getByLabelText("Brand colour"), "#1D4ED8");
    await user.type(branding.getByLabelText("Tagline"), "Learn with confidence");
    await user.click(branding.getByRole("button", { name: "Save changes" }));

    await waitFor(() =>
      expect(service.updateTenantSettings).toHaveBeenCalledWith("alpha-tuition", {
        branding: { primary_color: "#1d4ed8", tagline: "Learn with confidence" },
      }),
    );
  });

  it("validates fields with localized messages before saving", async () => {
    const user = userEvent.setup();
    service.getTenantSettings.mockResolvedValue(makeSettings());

    renderSettings();
    await screen.findByDisplayValue("Alpha Tuition");

    const profile = section("Business profile");
    await user.clear(profile.getByLabelText("Tuition business name"));
    await user.type(profile.getByLabelText("Contact email"), "not-an-email");
    await user.click(profile.getByRole("button", { name: "Save changes" }));

    expect(await profile.findByText("Enter the tuition business name.")).toBeInTheDocument();
    expect(profile.getByText("Enter a valid email address.")).toBeInTheDocument();
    expect(service.updateTenantSettings).not.toHaveBeenCalled();
  });

  it("does not allow automatic publication in manual mode", async () => {
    service.getTenantSettings.mockResolvedValue(makeSettings());

    renderSettings();
    await screen.findByDisplayValue("Alpha Tuition");

    expect(
      section("Result publication").getByLabelText("Enable automatic publication"),
    ).toBeDisabled();
    expect(
      screen.getByText(/Automatic publication never bypasses AI verification/),
    ).toBeInTheDocument();
  });

  it("shows server errors without losing the form", async () => {
    const user = userEvent.setup();
    service.getTenantSettings.mockResolvedValue(makeSettings());
    service.updateTenantSettings.mockRejectedValue(
      new ApiError("Validation failed.", {
        status: 422,
        code: "VALIDATION_ERROR",
        fields: { x: ["y"] },
      }),
    );

    renderSettings();
    await screen.findByDisplayValue("Alpha Tuition");

    const branding = section("Branding");
    await user.type(branding.getByLabelText("Tagline"), "x");
    await user.click(branding.getByRole("button", { name: "Save changes" }));

    expect(
      await branding.findByText("Some values were rejected. Please review the form and try again."),
    ).toBeInTheDocument();
    expect(branding.getByLabelText("Tagline")).toHaveValue("x");
  });

  it("is read-only without the manage permission", async () => {
    service.getTenantSettings.mockResolvedValue(makeSettings());
    const viewOnly = {
      ...makeContext(["tenant_owner"]),
      permissions: ["tenant.settings.view" as const],
    };

    renderSettings(viewOnly);
    await screen.findByDisplayValue("Alpha Tuition");

    expect(
      screen.getByText("You can view these settings but cannot change them."),
    ).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Save changes" })).toBeNull();
    expect(screen.getByLabelText("Tuition business name")).toBeDisabled();
  });

  it("shows a retryable error state", async () => {
    const user = userEvent.setup();
    service.getTenantSettings
      .mockRejectedValueOnce(new ApiError("x", { code: "NETWORK_ERROR" }))
      .mockResolvedValueOnce(makeSettings());

    renderSettings();

    await user.click(await screen.findByRole("button", { name: "Try again" }));

    expect(await screen.findByDisplayValue("Alpha Tuition")).toBeInTheDocument();
  });

  it("renders in Sinhala", async () => {
    setTestLocale("si");
    service.getTenantSettings.mockResolvedValue(makeSettings());

    renderSettings();

    expect(await screen.findByRole("heading", { name: "ආයතන පැතිකඩ" })).toBeInTheDocument();
    expect(screen.getAllByRole("button", { name: "වෙනස්කම් සුරකින්න" }).length).toBeGreaterThan(0);
  });
});
