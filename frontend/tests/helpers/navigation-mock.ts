import { vi } from "vitest";

/**
 * Shared mutable state for the mocked next/navigation module.
 * Usage in a test file:
 *   vi.mock("next/navigation", async () => (await import("../../helpers/navigation-mock")).navigationModule);
 */
export const navigation = {
  pathname: "/",
  search: "",
  params: {} as Record<string, string>,
  router: {
    push: vi.fn(),
    replace: vi.fn(),
    back: vi.fn(),
    forward: vi.fn(),
    refresh: vi.fn(),
    prefetch: vi.fn(),
  },
};

export function setLocation(pathname: string, search = "", params: Record<string, string> = {}) {
  navigation.pathname = pathname;
  navigation.search = search;
  navigation.params = params;
}

export function resetNavigation() {
  setLocation("/");
  Object.values(navigation.router).forEach((fn) => fn.mockReset());
}

export const navigationModule = {
  useRouter: () => navigation.router,
  usePathname: () => navigation.pathname,
  useSearchParams: () => new URLSearchParams(navigation.search),
  useParams: () => navigation.params,
  redirect: vi.fn(),
  notFound: vi.fn(),
};
