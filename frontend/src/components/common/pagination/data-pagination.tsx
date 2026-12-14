"use client";

import { ChevronLeft, ChevronRight } from "lucide-react";

import { Button } from "@/components/ui/button";
import { useLocale } from "@/providers/locale-provider";
import type { PaginationMeta } from "@/types/api";

interface DataPaginationProps {
  pagination: PaginationMeta;
  onPageChange: (page: number) => void;
  disabled?: boolean;
}

export function DataPagination({
  pagination,
  onPageChange,
  disabled = false,
}: DataPaginationProps) {
  const { t } = useLocale();

  const { current_page, last_page, from, to, total, has_more_pages } = pagination;

  return (
    <nav
      aria-label={t("pagination.label")}
      className="flex flex-col items-center justify-between gap-3 py-4 sm:flex-row"
    >
      <p aria-live="polite" className="text-sm text-muted-foreground">
        {total === 0
          ? t("pagination.empty")
          : from === null || to === null
            ? t("pagination.emptyPage", { total })
            : t("pagination.range", { from, to, total })}
      </p>

      <div className="flex items-center gap-2">
        <Button
          type="button"
          variant="outline"
          size="icon"
          aria-label={t("pagination.previous")}
          disabled={disabled || current_page <= 1}
          onClick={() => onPageChange(current_page - 1)}
        >
          <ChevronLeft aria-hidden="true" />
        </Button>

        <span className="px-2 text-sm">
          {t("pagination.page", {
            page: current_page,
            total: last_page,
          })}
        </span>

        <Button
          type="button"
          variant="outline"
          size="icon"
          aria-label={t("pagination.next")}
          disabled={disabled || !has_more_pages || current_page >= last_page}
          onClick={() => onPageChange(current_page + 1)}
        >
          <ChevronRight aria-hidden="true" />
        </Button>
      </div>
    </nav>
  );
}
