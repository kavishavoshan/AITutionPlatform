"use client";

import { useId, useRef, useState, type DragEvent } from "react";
import { Download, Eye, FileText, LoaderCircle, Trash2, Upload } from "lucide-react";
import { toast } from "sonner";

import { ConfirmDialog } from "@/components/forms/confirm-dialog";
import { NativeSelect } from "@/components/forms/native-select";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Progress } from "@/components/ui/progress";
import { SectionCard } from "@/features/academics/components/student-detail-page";
import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { useRemoveExamFile, useUploadExamFile } from "@/hooks/exams/use-exams";
import { downloadFile } from "@/lib/csv";
import { getTenantAdminErrorMessage } from "@/lib/tenant-admin/error-messages";
import { useLocale } from "@/providers/locale-provider";
import { fetchExamFile } from "@/services/tenant/exams-service";
import type { TranslationKey } from "@/lib/i18n/messages/en";
import type { ExamDetail, ExamFile, FilePurpose } from "@/types/exams";

const PURPOSES: FilePurpose[] = ["question_paper", "model_answer", "reference"];
const ACCEPT = ".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp";
const ALLOWED_EXTENSIONS = ["pdf", "jpg", "jpeg", "png", "webp"];
/** Platform maximum; tenant limits may be lower and are enforced by the server. */
const MAX_BYTES = 10 * 1024 * 1024;

function formatSize(bytes: number): string {
  return bytes < 1024 * 1024
    ? `${Math.ceil(bytes / 1024)} KB`
    : `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/** Rejection codes with a dedicated explanation; others use a generic message. */
const REJECTION_CODES = [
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

function FileStatus({ file }: { file: ExamFile }) {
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

  if (file.status === "rejected") {
    return <Badge variant="destructive">{t("files.status.rejected")}</Badge>;
  }

  if (!file.usable) {
    return <Badge variant="destructive">{t("files.status.unavailable")}</Badge>;
  }

  // Ready. "not_scanned" is a development bypass and is never presented as scanned.
  return file.scan_status === "not_scanned" ? (
    <Badge variant="outline">{t("files.status.notScanned")}</Badge>
  ) : (
    <Badge variant="outline">{t("files.status.ready")}</Badge>
  );
}

function rejectionKey(code: string | null): TranslationKey {
  return (REJECTION_CODES as readonly string[]).includes(code ?? "")
    ? (`files.rejection.${code}` as TranslationKey)
    : "files.rejection.generic";
}

/**
 * Upload, list, preview, download and remove examination files. Files are
 * fetched with the session and handled as in-memory Blobs; no storage URL is
 * shown or stored, and nothing is written to browser storage. New uploads
 * are checked (isolated inspection and malware scanning) in the background;
 * only ready files can be opened.
 */
export function ExamFilesCard({ exam, canManage }: { exam: ExamDetail; canManage: boolean }) {
  const { t } = useLocale();
  const context = useActiveTenant();
  const inputId = useId();
  const inputRef = useRef<HTMLInputElement>(null);
  const [purpose, setPurpose] = useState<FilePurpose>("question_paper");
  const [progress, setProgress] = useState<number | null>(null);
  const [localError, setLocalError] = useState<string | null>(null);
  const [dragging, setDragging] = useState(false);
  const [removing, setRemoving] = useState<ExamFile | null>(null);
  const [opening, setOpening] = useState<string | null>(null);
  const upload = useUploadExamFile(exam.public_id);
  const remove = useRemoveExamFile(exam.public_id);
  const editable = canManage && exam.current_version.editable;
  const files = exam.current_version.files;

  const start = (file: File | undefined) => {
    setLocalError(null);
    if (!file) return;

    const extension = file.name.split(".").pop()?.toLowerCase() ?? "";
    if (!ALLOWED_EXTENSIONS.includes(extension)) {
      setLocalError(t("files.errors.type"));
      return;
    }
    if (file.size > MAX_BYTES) {
      setLocalError(t("files.errors.size"));
      return;
    }

    setProgress(0);
    upload.mutate(
      { purpose, file, onProgress: setProgress },
      {
        onSuccess: () => toast.success(t("files.uploaded")),
        onSettled: () => {
          setProgress(null);
          if (inputRef.current) inputRef.current.value = "";
        },
      },
    );
  };

  const open = async (file: ExamFile, inline: boolean) => {
    if (!context) return;
    setOpening(file.public_id);

    try {
      const blob = await fetchExamFile(context.tenant.slug, exam.public_id, file.public_id, inline);
      if (inline) {
        const url = URL.createObjectURL(new Blob([blob], { type: file.mime }));
        window.open(url, "_blank", "noopener,noreferrer");
        // Released after the new tab has loaded the in-memory copy.
        setTimeout(() => URL.revokeObjectURL(url), 60_000);
      } else {
        downloadFile(blob, file.original_name);
      }
    } catch (error) {
      const message = getTenantAdminErrorMessage(error);
      toast.error(t(message.key, message.params));
    } finally {
      setOpening(null);
    }
  };

  const onDrop = (event: DragEvent<HTMLDivElement>) => {
    event.preventDefault();
    setDragging(false);
    if (editable && !upload.isPending) start(event.dataTransfer.files[0]);
  };

  return (
    <SectionCard title={t("files.title")} description={t("files.hint")}>
      {editable && (
        <div className="space-y-3">
          <div className="grid gap-2 sm:grid-cols-[1fr_auto]">
            <div>
              <Label htmlFor={`${inputId}-purpose`} className="sr-only">
                {t("files.purpose")}
              </Label>
              <NativeSelect
                id={`${inputId}-purpose`}
                value={purpose}
                onChange={(event) => setPurpose(event.target.value as FilePurpose)}
              >
                {PURPOSES.map((item) => (
                  <option key={item} value={item}>
                    {t(`files.purposes.${item}`)}
                  </option>
                ))}
              </NativeSelect>
            </div>
          </div>
          <div
            onDragOver={(event) => {
              event.preventDefault();
              setDragging(true);
            }}
            onDragLeave={() => setDragging(false)}
            onDrop={onDrop}
            className={`flex flex-col items-center gap-2 rounded-lg border-2 border-dashed p-6 text-center ${dragging ? "border-primary bg-muted/50" : ""}`}
          >
            <Upload aria-hidden="true" className="size-6 text-muted-foreground" />
            <p className="text-sm">{t("files.drop")}</p>
            <p className="text-xs text-muted-foreground">{t("files.formats")}</p>
            <input
              ref={inputRef}
              id={inputId}
              type="file"
              accept={ACCEPT}
              className="sr-only"
              disabled={upload.isPending}
              onChange={(event) => start(event.target.files?.[0])}
            />
            <Button
              type="button"
              variant="outline"
              size="sm"
              disabled={upload.isPending}
              onClick={() => inputRef.current?.click()}
            >
              {t("files.choose")}
            </Button>
          </div>
          {progress !== null && (
            <div className="space-y-1" aria-live="polite">
              <Progress value={progress} aria-label={t("files.progress")} />
              <p className="text-xs text-muted-foreground">
                {t("files.uploading", { percent: progress })}
              </p>
            </div>
          )}
          {localError && (
            <p role="alert" className="text-sm text-destructive">
              {localError}
            </p>
          )}
          <MutationError error={upload.error} />
        </div>
      )}
      {files.length === 0 ? (
        <p className="text-sm text-muted-foreground">{t("files.none")}</p>
      ) : (
        <ul className="divide-y rounded-lg border">
          {files.map((file) => (
            <li
              key={`${file.purpose}-${file.public_id}`}
              className="flex flex-wrap items-center justify-between gap-2 p-3"
            >
              <div className="flex min-w-0 items-center gap-2">
                <FileText aria-hidden="true" className="size-4 shrink-0 text-muted-foreground" />
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium">{file.original_name}</p>
                  <p className="text-xs text-muted-foreground">
                    {formatSize(file.size_bytes)}
                    {file.page_count !== null &&
                      ` · ${t("files.pages", { count: file.page_count })}`}
                  </p>
                  {file.status === "rejected" && (
                    <p className="text-xs text-destructive">
                      {t(rejectionKey(file.rejection_code))}
                    </p>
                  )}
                </div>
                <Badge variant="outline">{t(`files.purposes.${file.purpose}`)}</Badge>
                <FileStatus file={file} />
              </div>
              <div className="flex gap-1">
                {file.usable && (
                  <>
                    <Button
                      type="button"
                      variant="ghost"
                      size="sm"
                      disabled={opening === file.public_id}
                      onClick={() => void open(file, true)}
                    >
                      {opening === file.public_id ? (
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
                      disabled={opening === file.public_id}
                      onClick={() => void open(file, false)}
                      aria-label={t("files.downloadNamed", { name: file.original_name })}
                    >
                      <Download aria-hidden="true" />
                    </Button>
                  </>
                )}
                {editable && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={() => setRemoving(file)}
                    aria-label={t("files.removeNamed", { name: file.original_name })}
                  >
                    <Trash2 aria-hidden="true" />
                  </Button>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
      {!exam.current_version.editable && files.length > 0 && (
        <p className="text-xs text-muted-foreground">{t("files.locked")}</p>
      )}
      <ConfirmDialog
        open={removing !== null}
        onOpenChange={(next) => (!next ? setRemoving(null) : undefined)}
        pending={remove.isPending}
        destructive
        title={t("files.confirmRemoveTitle")}
        description={t("files.confirmRemoveDescription", { name: removing?.original_name ?? "" })}
        confirmLabel={t("files.remove")}
        onConfirm={() => {
          if (!removing) return;
          remove.mutate(removing.public_id, {
            onSuccess: () => {
              setRemoving(null);
              toast.success(t("files.removed"));
            },
            onError: () => setRemoving(null),
          });
        }}
      />
      <MutationError error={remove.error} />
    </SectionCard>
  );
}
