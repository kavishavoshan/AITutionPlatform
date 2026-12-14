"use client";

import { CircleAlert } from "lucide-react";

import { Button } from "@/components/ui/button";
import { useLocale } from "@/providers/locale-provider";

interface ErrorStateProps {
  title?: string;
  message?: string;
  requestId?: string | null;
  onRetry?: () => void;
}

export function ErrorState({ title, message, requestId, onRetry }: ErrorStateProps) {
  const { t } = useLocale();

  return (
    <div className="flex min-h-40 flex-col items-center justify-center gap-3 rounded-lg border p-6 text-center">
      <div role="alert" className="space-y-2">
        <CircleAlert aria-hidden="true" className="mx-auto size-8 text-destructive" />

        <h2 className="font-semibold">{title ?? t("common.error")}</h2>

        <p className="text-sm text-muted-foreground">{message ?? t("common.errorDescription")}</p>

        {requestId && (
          <p className="font-mono text-xs break-all text-muted-foreground">
            {t("common.requestId")}: {requestId}
          </p>
        )}
      </div>

      {onRetry && (
        <Button type="button" variant="outline" onClick={onRetry}>
          {t("common.retry")}
        </Button>
      )}
    </div>
  );
}
