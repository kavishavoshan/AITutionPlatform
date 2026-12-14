"use client";

import { usePathname, useSearchParams } from "next/navigation";

/** Current relative URL (path + query). Requires a Suspense boundary. */
export function useCurrentLocation(): string {
  const pathname = usePathname();
  const searchParams = useSearchParams();
  const query = searchParams.toString();

  return query ? `${pathname}?${query}` : pathname;
}
