"use client";

import { Badge } from "@/components/ui/badge";
import { useLocale } from "@/providers/locale-provider";
import type { ExamStatus, SchemeSummary } from "@/types/exams";

export function ExamStatusBadge({ status }: { status: ExamStatus }) {
  const { t } = useLocale();
  const variant =
    status === "published"
      ? "default"
      : status === "draft" || status === "archived"
        ? "outline"
        : "secondary";

  return <Badge variant={variant}>{t(`exams.status.${status}`)}</Badge>;
}

export function SchemeStatusBadge({ status }: { status: SchemeSummary["status"] }) {
  const { t } = useLocale();

  return (
    <Badge variant={status === "approved" ? "default" : "outline"}>
      {t(`schemes.status.${status}`)}
    </Badge>
  );
}

/** Formats an ISO instant in the tenant's time zone. */
export function useFormatInstant() {
  const { locale } = useLocale();

  return (value: string | null | undefined, timeZone: string) =>
    value
      ? new Intl.DateTimeFormat(locale === "si" ? "si-LK" : "en-GB", {
          dateStyle: "medium",
          timeStyle: "short",
          timeZone,
        }).format(new Date(value))
      : "—";
}
