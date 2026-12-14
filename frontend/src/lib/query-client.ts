import { MutationCache, QueryCache, QueryClient } from "@tanstack/react-query";

import { handleGlobalAuthError } from "@/lib/auth/auth-error-handler";

export function createQueryClient() {
  const client: QueryClient = new QueryClient({
    queryCache: new QueryCache({
      onError: (error, query) =>
        handleGlobalAuthError(client, error, { queryKey: query.queryKey, meta: query.meta }),
    }),
    mutationCache: new MutationCache({
      onError: (error, _variables, _context, mutation) =>
        handleGlobalAuthError(client, error, { meta: mutation.meta }),
    }),
    defaultOptions: {
      queries: {
        staleTime: 30 * 1000,
        gcTime: 5 * 60 * 1000,
        retry: false,
        refetchOnWindowFocus: false,
      },
      mutations: {
        retry: false,
      },
    },
  });

  return client;
}
