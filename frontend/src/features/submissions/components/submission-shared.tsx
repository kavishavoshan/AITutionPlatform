"use client";

import { useState } from "react";
import { Download, Eye, LoaderCircle } from "lucide-react";
import { toast } from "sonner";

import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { downloadFile } from "@/lib/csv";
import type { TranslationKey } from "@/lib/i18n/messages/en";
import { getTenantAdminErrorMessage } from "@/lib/tenant-admin/error-messages";
import { useLocale } from "@/providers/locale-provider";
import type { AnswerFile, Submission } from "@/types/submissions";

export function formatSize(bytes: number): string {
  return bytes < 1024 * 1024
    ? `${Math.ceil(bytes / 1024)} KB`
    : `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

export function SubmissionStatusBadge({ status }: { status: string }) {
  const { t } = useLocale();
  const variant =
    status === "draft" || status === "not_started"
      ? "outline"
      : status === "failed"
        ? "destructive"
        : "default";

  return <Badge variant={variant}>{t(`submissions.status.${status}` as TranslationKey)}</Badge>;
}

export function AvailabilityBadge({
  availability,
}: {
  availability: "upcoming" | "open" | "closed";
}) {
  const { t } = useLocale();

  return (
    <Badge
      variant={
        availability === "open" ? "default" : availability === "upcoming" ? "secondary" : "outline"
      }
    >
      {t(`studentExams.availability.${availability}`)}
    </Badge>
  );
}

const REJECTIONS = [
  "FILE_UNREADABLE",
  "FILE_ENCRYPTED",
  "TOO_MANY_PAGES",
  "IMAGE_TOO_LARGE",
  "MALWARE_DETECTED",
  "INSPECTION_TIMEOUT",
  "INSPECTION_CRASHED",
  "SCAN_FAILED",
  "SCAN_UNAVAILABLE",
] as const;

export function AnswerFileStatus({ file }: { file: AnswerFile }) {
  const { t } = useLocale();

  if (file.status === "pending") {
    return (
      <Badge variant="secondary" className="gap-1">
        <LoaderCircle
          aria-hidden="true"
          className="size-3 animate-spin motion-reduce:animate-none"
        />
        {t("files.status.pending")}
      </Badge>
    );
  }

  if (!file.usable) {
    return <Badge variant="destructive">{t("files.status.rejected")}</Badge>;
  }

  return <Badge variant="outline">{t("files.status.ready")}</Badge>;
}

export function rejectionKey(code: string | null): TranslationKey {
  return (REJECTIONS as readonly string[]).includes(code ?? "")
    ? (`files.rejection.${code}` as TranslationKey)
    : "files.rejection.generic";
}

/**
 * Preview and download buttons for a private file fetched with the session
 * as an in-memory Blob. Object URLs are revoked; nothing is stored.
 */
export function FileOpenButtons({
  name,
  mime,
  fetcher,
}: {
  name: string;
  mime: string;
  fetcher: (inline: boolean) => Promise<Blob>;
}) {
  const { t } = useLocale();
  const [busy, setBusy] = useState(false);

  const open = async (inline: boolean) => {
    setBusy(true);
    try {
      const blob = await fetcher(inline);
      if (inline) {
        const url = URL.createObjectURL(new Blob([blob], { type: mime }));
        window.open(url, "_blank", "noopener,noreferrer");
        setTimeout(() => URL.revokeObjectURL(url), 60_000);
      } else {
        downloadFile(blob, name);
      }
    } catch (error) {
      const message = getTenantAdminErrorMessage(error);
      toast.error(t(message.key, message.params));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="flex gap-1">
      <Button
        type="button"
        variant="ghost"
        size="sm"
        disabled={busy}
        onClick={() => void open(true)}
      >
        {busy ? (
          <LoaderCircle aria-hidden="true" className="animate-spin" />
        ) : (
          <Eye aria-hidden="true" />
        )}
        {t("files.preview")}
      </Button>
      <Button
        type="button"
        variant="ghost"
        size="sm"
        disabled={busy}
        onClick={() => void open(false)}
        aria-label={t("files.downloadNamed", { name })}
      >
        <Download aria-hidden="true" />
      </Button>
    </div>
  );
}

export function phaseKey(submission: Submission): TranslationKey {
  return `submissions.phase.${submission.phase}` as TranslationKey;
}
