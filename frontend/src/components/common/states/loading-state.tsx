"use client";

import { LoaderCircle } from "lucide-react";
import { useLocale } from "@/providers/locale-provider";

interface LoadingStateProps {
  message?: string;
}

export function LoadingState({ message }: LoadingStateProps) {
  const { t } = useLocale();

  return (
    <div
      role="status"
      aria-live="polite"
      className="flex min-h-40 flex-col items-center justify-center gap-3 p-6"
    >
      <LoaderCircle
        aria-hidden="true"
        className="size-7 animate-spin text-muted-foreground motion-reduce:animate-none"
      />
      <p className="text-sm text-muted-foreground">{message ?? t("common.loading")}</p>
    </div>
  );
}
