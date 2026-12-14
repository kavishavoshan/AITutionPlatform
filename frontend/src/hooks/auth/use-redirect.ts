"use client";

import { useEffect, useRef } from "react";
import { useRouter } from "next/navigation";

/**
 * Performs a single client-side replace navigation whenever `target` changes
 * to a non-null value. Repeated renders with the same target do not trigger
 * duplicate navigations.
 */
export function useRedirect(target: string | null): void {
  const router = useRouter();
  const lastTarget = useRef<string | null>(null);

  useEffect(() => {
    if (target === null) {
      lastTarget.current = null;
      return;
    }

    if (lastTarget.current === target) {
      return;
    }

    lastTarget.current = target;
    router.replace(target);
  }, [router, target]);
}
