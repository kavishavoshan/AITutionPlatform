import { act, renderHook } from "@testing-library/react";
import { QueryClientProvider } from "@tanstack/react-query";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import { useUpdateTenantSettings } from "@/hooks/tenant-admin/use-tenant-settings";
import { useCreateTenantUser } from "@/hooks/tenant-admin/use-tenant-users";
import { advanceSessionGeneration } from "@/lib/auth/session-generation";
import { queryKeys } from "@/lib/query-keys";
import * as settingsService from "@/services/tenant/settings-service";
import * as usersService from "@/services/tenant/users-service";
import type { CreatedTenantUser, TenantSettings } from "@/types/tenant-admin";

import { TENANT_A, TENANT_B, makeContext, makeUser } from "../../helpers/auth-fixtures";
import { createTestQueryClient } from "../../helpers/render";
import { makeSettings, makeTenantUser } from "../../helpers/tenant-admin-fixtures";

vi.mock("@/services/tenant/settings-service");
vi.mock("@/services/tenant/users-service");

const settings = vi.mocked(settingsService);
const users = vi.mocked(usersService);

function setup<T>(hook: () => T) {
  const client = createTestQueryClient({ status: "authenticated", user: makeUser() });
  let context = makeContext(["tenant_owner"], TENANT_A);
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>
      <ActiveTenantProvider context={context}>{children}</ActiveTenantProvider>
    </QueryClientProvider>
  );
  const rendered = renderHook(hook, { wrapper });

  return {
    client,
    ...rendered,
    switchTenant() {
      context = makeContext(["tenant_owner"], TENANT_B);
      rendered.rerender();
    },
  };
}

function deferred<T>() {
  let resolve: (value: T) => void = () => undefined;
  const promise = new Promise<T>((r) => (resolve = r));
  return { promise, resolve };
}

beforeEach(() => {
  vi.resetAllMocks();
});

describe("Tenant-bound mutations", () => {
  it("send the request to, and cache the response under, the tenant they started in", async () => {
    const response = deferred<TenantSettings>();
    settings.updateTenantSettings.mockReturnValue(response.promise);
    const { client, result, switchTenant } = setup(() => useUpdateTenantSettings());

    act(() => result.current.mutate({ branding: { tagline: "Alpha" } }));
    switchTenant();
    await act(async () =>
      response.resolve(makeSettings({ branding: { primary_color: null, tagline: "Alpha" } })),
    );

    expect(settings.updateTenantSettings).toHaveBeenCalledWith("alpha-tuition", {
      branding: { tagline: "Alpha" },
    });
    expect(
      client.getQueryData(queryKeys.tenantResource(TENANT_B.public_id, "settings")),
    ).toBeUndefined();
    expect(
      client.getQueryData<TenantSettings>(queryKeys.tenantResource(TENANT_A.public_id, "settings"))
        ?.branding.tagline,
    ).toBe("Alpha");
  });

  it("do not notify a component that unmounted before the response arrived", async () => {
    const response = deferred<TenantSettings>();
    settings.updateTenantSettings.mockReturnValue(response.promise);
    const onSuccess = vi.fn();
    const { result, unmount } = setup(() => useUpdateTenantSettings());

    act(() => result.current.mutate({ branding: { tagline: "x" } }, { onSuccess }));
    unmount();
    await act(async () => response.resolve(makeSettings()));

    expect(onSuccess).not.toHaveBeenCalled();
  });

  it("never hand a temporary password to a different session", async () => {
    const response = deferred<CreatedTenantUser>();
    users.createTenantUser.mockReturnValue(response.promise);
    const onSuccess = vi.fn();
    const { client, result, unmount } = setup(() => useCreateTenantUser());

    act(() =>
      result.current.mutate(
        { name: "A", email: "a@example.test", role: "tutor", contact_phone: "", bio: "" },
        { onSuccess },
      ),
    );
    // Sign-out / sign-in as another user while the request is pending.
    act(() => advanceSessionGeneration());
    await act(async () =>
      response.resolve({ user: makeTenantUser(), temporary_password: "Temp0raryPassw0rd!" }),
    );

    expect(onSuccess).not.toHaveBeenCalled();
    const cached = JSON.stringify(
      client
        .getQueryCache()
        .getAll()
        .map((query) => query.state.data),
    );
    expect(cached).not.toContain("Temp0raryPassw0rd!");

    // The hook never exposes mutation data, so a component cannot render it,
    // and with gcTime 0 the response leaves the mutation cache on unmount.
    expect(result.current).not.toHaveProperty("data");
    unmount();
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)));
    expect(
      JSON.stringify(
        client
          .getMutationCache()
          .getAll()
          .map((mutation) => mutation.state.data),
      ),
    ).not.toContain("Temp0raryPassw0rd!");
  });

  it("notify the caller when the session and component are unchanged", async () => {
    users.createTenantUser.mockResolvedValue({
      user: makeTenantUser(),
      temporary_password: "Temp0raryPassw0rd!",
    });
    const onSuccess = vi.fn();
    const { result } = setup(() => useCreateTenantUser());

    await act(async () => {
      result.current.mutate(
        { name: "A", email: "a@example.test", role: "tutor", contact_phone: "", bio: "" },
        { onSuccess },
      );
    });

    expect(onSuccess).toHaveBeenCalledWith(
      expect.objectContaining({ temporary_password: "Temp0raryPassw0rd!" }),
    );
  });
});
