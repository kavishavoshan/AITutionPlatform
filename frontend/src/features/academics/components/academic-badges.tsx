"use client";

import { Badge } from "@/components/ui/badge";
import { useLocale } from "@/providers/locale-provider";

export function RecordStatusBadge({ status }: { status: "active" | "inactive" }) {
  const { t } = useLocale();

  return (
    <Badge variant={status === "active" ? "secondary" : "outline"}>
      {status === "active" ? t("academics.status.active") : t("academics.status.inactive")}
    </Badge>
  );
}

export function EnrollmentStatusBadge({ status }: { status: "active" | "ended" }) {
  const { t } = useLocale();

  return (
    <Badge variant={status === "active" ? "secondary" : "outline"}>
      {status === "active" ? t("academics.enrollment.active") : t("academics.enrollment.ended")}
    </Badge>
  );
}

/** Formats ISO dates for display in the active locale; "—" when empty. */
export function useFormatDate() {
  const { locale } = useLocale();

  return (value: string | null | undefined) =>
    value
      ? new Intl.DateTimeFormat(locale === "si" ? "si-LK" : "en-GB", {
          dateStyle: "medium",
        }).format(new Date(value))
      : "—";
}
