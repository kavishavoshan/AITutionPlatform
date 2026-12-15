"use client";

import { useEffect, useState, type Dispatch, type SetStateAction } from "react";

const SEARCH_DEBOUNCE_MS = 300;

/**
 * Debounced search text for list filters. Applying a new search returns the
 * list to its first page.
 */
export function useDebouncedSearch<F extends { search: string; page: number }>(
  setFilters: Dispatch<SetStateAction<F>>,
) {
  const [input, setInput] = useState("");

  useEffect(() => {
    const timer = setTimeout(() => {
      setFilters((current) =>
        current.search === input ? current : { ...current, search: input, page: 1 },
      );
    }, SEARCH_DEBOUNCE_MS);

    return () => clearTimeout(timer);
  }, [input, setFilters]);

  return [input, setInput] as const;
}
