"use client";

import { Inbox } from "lucide-react";

import { Button } from "@/components/ui/button";
import { useLocale } from "@/providers/locale-provider";

interface EmptyStateProps {
  title?: string;
  description?: string;
  actionLabel?: string;
  onAction?: () => void;
}

export function EmptyState({ title, description, actionLabel, onAction }: EmptyStateProps) {
  const { t } = useLocale();

  return (
    <div className="flex min-h-40 flex-col items-center justify-center gap-3 rounded-lg border border-dashed p-6 text-center">
      <Inbox aria-hidden="true" className="size-8 text-muted-foreground" />

      <h2 className="font-semibold">{title ?? t("common.empty")}</h2>

      <p className="text-sm text-muted-foreground">{description ?? t("common.emptyDescription")}</p>

      {actionLabel && onAction && (
        <Button type="button" onClick={onAction}>
          {actionLabel}
        </Button>
      )}
    </div>
  );
}
