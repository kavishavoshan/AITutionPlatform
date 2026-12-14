import { render } from "@testing-library/react";
import { QueryClientProvider, type QueryClient } from "@tanstack/react-query";
import type { ReactElement, ReactNode } from "react";

import { LOCALE_STORAGE_KEY, type Locale } from "@/lib/i18n/locales";
import { createQueryClient } from "@/lib/query-client";
import { queryKeys } from "@/lib/query-keys";
import { AuthSessionProvider } from "@/providers/auth-session-provider";
import { LocaleProvider } from "@/providers/locale-provider";
import type { SessionState } from "@/types/auth";

export function setTestLocale(locale: Locale) {
  window.localStorage.setItem(LOCALE_STORAGE_KEY, locale);
  window.dispatchEvent(new StorageEvent("storage", { key: LOCALE_STORAGE_KEY }));
}

export function resetTestLocale() {
  window.localStorage.clear();
  window.dispatchEvent(new StorageEvent("storage", { key: LOCALE_STORAGE_KEY }));
}

export function createTestQueryClient(session?: SessionState): QueryClient {
  const client = createQueryClient();

  if (session) {
    client.setQueryData(queryKeys.auth.session(), session);
  }

  return client;
}

export function renderWithProviders(
  ui: ReactElement,
  client: QueryClient = createTestQueryClient(),
) {
  function Providers({ children }: { children: ReactNode }) {
    return (
      <LocaleProvider>
        <QueryClientProvider client={client}>
          <AuthSessionProvider>{children}</AuthSessionProvider>
        </QueryClientProvider>
      </LocaleProvider>
    );
  }

  return { client, ...render(ui, { wrapper: Providers }) };
}
