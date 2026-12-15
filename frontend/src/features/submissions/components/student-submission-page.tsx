"use client";

import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { useId, useRef, useState } from "react";
import {
  ArrowDown,
  ArrowLeft,
  ArrowUp,
  Camera,
  CheckCircle2,
  FileText,
  Trash2,
  Upload,
} from "lucide-react";
import { toast } from "sonner";

import { ErrorState, LoadingState } from "@/components/common/states";
import { PageNotFoundState } from "@/features/auth/components/auth-states";
import { ConfirmDialog } from "@/components/forms/confirm-dialog";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Button, buttonVariants } from "@/components/ui/button";
import { Progress } from "@/components/ui/progress";
import { SectionCard } from "@/features/academics/components/student-detail-page";
import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import { useFormatInstant } from "@/features/exams/components/exam-badges";
import {
  AnswerFileStatus,
  FileOpenButtons,
  formatSize,
  phaseKey,
  rejectionKey,
  SubmissionStatusBadge,
} from "@/features/submissions/components/submission-shared";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import {
  useDiscardSubmission,
  useFinalizeSubmission,
  useMySubmission,
  useRemoveAnswer,
  useReorderAnswers,
  useUploadAnswer,
} from "@/hooks/submissions/use-submissions";
import { ApiError } from "@/lib/api/api-error";
import { publicIdSchema } from "@/lib/auth/schemas";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import { fetchMyAnswerFile } from "@/services/tenant/submissions-service";
import type { Submission } from "@/types/submissions";

const ACCEPT = ".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp";
const ALLOWED = ["pdf", "jpg", "jpeg", "png", "webp"];
/** Platform maximum; tenant limits may be lower and are enforced by the server. */
const MAX_BYTES = 10 * 1024 * 1024;

/** /student/submissions/[submissionId] (AIT-027). */
export function StudentSubmissionPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const params = useParams<{ submissionId: string }>();
  const valid = publicIdSchema.safeParse(params.submissionId).success;
  const submission = useMySubmission(valid ? params.submissionId : "");

  if (!context) return null;

  const back = (
    <Link
      href={tenantWorkspacePath(context.tenant.slug, "student", "submissions")}
      className={buttonVariants({ variant: "outline" })}
    >
      <ArrowLeft aria-hidden="true" />
      {t("submissions.back")}
    </Link>
  );

  if (!valid || (submission.error instanceof ApiError && submission.error.status === 404)) {
    return (
      <PageContainer>
        <PageNotFoundState />
        {back}
      </PageContainer>
    );
  }

  if (submission.isPending) {
    return (
      <PageContainer>
        <LoadingState message={t("submissions.loading")} />
      </PageContainer>
    );
  }

  if (submission.isError || !submission.data) {
    const message = getLoadErrorMessage(submission.error);
    return (
      <PageContainer>
        <ErrorState
          message={t(message.key, message.params)}
          requestId={message.requestId}
          onRetry={() => void submission.refetch()}
        />
      </PageContainer>
    );
  }

  const data = submission.data;

  return (
    <PageContainer>
      <PageHeader
        title={data.exam.title}
        description={t("submissions.attempt", { attempt: data.attempt_no })}
        actions={back}
      />
      {data.status === "draft" ? (
        <DraftEditor
          submission={data}
          slug={context.tenant.slug}
          onReload={() => void submission.refetch()}
        />
      ) : (
        <Receipt submission={data} slug={context.tenant.slug} />
      )}
    </PageContainer>
  );
}

function DraftEditor({
  submission,
  slug,
  onReload,
}: {
  submission: Submission;
  slug: string;
  onReload: () => void;
}) {
  const { t } = useLocale();
  const router = useRouter();
  const formatInstant = useFormatInstant();
  const inputId = useId();
  const fileInput = useRef<HTMLInputElement>(null);
  const cameraInput = useRef<HTMLInputElement>(null);
  const [progress, setProgress] = useState<{
    index: number;
    total: number;
    percent: number;
  } | null>(null);
  const [localError, setLocalError] = useState<string | null>(null);
  const [confirming, setConfirming] = useState(false);
  const [discarding, setDiscarding] = useState(false);
  const upload = useUploadAnswer(submission.public_id);
  const remove = useRemoveAnswer(submission.public_id);
  const reorder = useReorderAnswers(submission.public_id);
  const finalize = useFinalizeSubmission(submission.public_id);
  const discard = useDiscardSubmission(submission.public_id);
  const open = submission.schedule.availability === "open";
  const busy = upload.isPending || remove.isPending || reorder.isPending || finalize.isPending;
  const stale = [reorder.error, finalize.error].some(
    (e) => e instanceof ApiError && e.code === "STALE_SUBMISSION",
  );

  const uploadOne = (file: File, index: number, total: number) =>
    new Promise<boolean>((resolve) => {
      setProgress({ index, total, percent: 0 });
      upload.mutate(
        { file, onProgress: (percent) => setProgress({ index, total, percent }) },
        { onSuccess: () => resolve(true), onError: () => resolve(false) },
      );
    });

  const startUploads = async (list: FileList | null) => {
    setLocalError(null);
    const files = Array.from(list ?? []);

    for (const file of files) {
      const extension = file.name.split(".").pop()?.toLowerCase() ?? "";
      if (!ALLOWED.includes(extension) && !file.type.startsWith("image/")) {
        setLocalError(t("files.errors.type"));
        return;
      }
      if (file.size > MAX_BYTES) {
        setLocalError(t("files.errors.size"));
        return;
      }
    }

    for (const [index, file] of files.entries()) {
      // Sequential: the order of selection becomes the initial page order.
      if (!(await uploadOne(file, index + 1, files.length))) break;
    }

    setProgress(null);
    if (fileInput.current) fileInput.current.value = "";
    if (cameraInput.current) cameraInput.current.value = "";
  };

  const move = (from: number, to: number) => {
    const order = submission.files.map((file) => file.public_id);
    const [item] = order.splice(from, 1);
    order.splice(to, 0, item!);
    reorder.mutate({ files: order, lockVersion: submission.lock_version });
  };

  return (
    <div className="space-y-6">
      <Alert variant={submission.phase === "has_rejected" ? "destructive" : "default"}>
        <AlertTitle>{t(phaseKey(submission))}</AlertTitle>
        <AlertDescription>
          {open
            ? t("submissions.deadline", {
                time: formatInstant(
                  submission.schedule.effective_close_at,
                  submission.schedule.timezone,
                ),
              })
            : t("submissions.graceUntil", {
                time: formatInstant(
                  submission.schedule.finalize_until,
                  submission.schedule.timezone,
                ),
              })}
        </AlertDescription>
      </Alert>

      {!open && submission.files.some((file) => file.status === "rejected") && (
        <Alert variant="destructive">
          <AlertDescription>
            {t("submissions.rejectedAfterDeadline", {
              time: formatInstant(submission.schedule.finalize_until, submission.schedule.timezone),
            })}
          </AlertDescription>
        </Alert>
      )}

      {open && (
        <SectionCard
          title={t("submissions.upload.title")}
          description={t("submissions.upload.hint")}
        >
          <div className="flex flex-wrap gap-2">
            <input
              ref={fileInput}
              id={inputId}
              type="file"
              multiple
              accept={ACCEPT}
              className="sr-only"
              disabled={busy}
              onChange={(event) => void startUploads(event.target.files)}
            />
            <input
              ref={cameraInput}
              type="file"
              accept="image/*"
              capture="environment"
              className="sr-only"
              aria-label={t("submissions.upload.camera")}
              disabled={busy}
              onChange={(event) => void startUploads(event.target.files)}
            />
            <Button type="button" disabled={busy} onClick={() => fileInput.current?.click()}>
              <Upload aria-hidden="true" />
              {t("submissions.upload.choose")}
            </Button>
            <Button
              type="button"
              variant="outline"
              disabled={busy}
              onClick={() => cameraInput.current?.click()}
            >
              <Camera aria-hidden="true" />
              {t("submissions.upload.camera")}
            </Button>
          </div>
          {progress && (
            <div className="space-y-1" aria-live="polite">
              <Progress value={progress.percent} aria-label={t("files.progress")} />
              <p className="text-xs text-muted-foreground">
                {t("submissions.upload.progress", {
                  index: progress.index,
                  total: progress.total,
                  percent: progress.percent,
                })}
              </p>
            </div>
          )}
          {localError && (
            <p role="alert" className="text-sm text-destructive">
              {localError}
            </p>
          )}
          <MutationError error={upload.error} />
        </SectionCard>
      )}

      <SectionCard title={t("submissions.files.title")} description={t("submissions.files.hint")}>
        {submission.files.length === 0 ? (
          <p className="text-sm text-muted-foreground">{t("submissions.files.none")}</p>
        ) : (
          <ol className="divide-y rounded-lg border" aria-label={t("submissions.files.title")}>
            {submission.files.map((file, index) => (
              <li
                key={file.public_id}
                className="flex flex-wrap items-center justify-between gap-2 p-3"
              >
                <div className="flex min-w-0 items-center gap-2">
                  <span className="w-6 text-center text-sm font-semibold tabular-nums">
                    {index + 1}
                  </span>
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
                  <AnswerFileStatus file={file} />
                </div>
                <div className="flex items-center gap-1">
                  {file.usable && (
                    <FileOpenButtons
                      name={file.original_name}
                      mime={file.mime}
                      fetcher={(inline) =>
                        fetchMyAnswerFile(slug, submission.public_id, file.public_id, inline)
                      }
                    />
                  )}
                  {!open && file.status === "rejected" && (
                    // During the grace period only rejected files can be removed.
                    <Button
                      type="button"
                      variant="ghost"
                      size="sm"
                      disabled={busy}
                      onClick={() => remove.mutate(file.public_id)}
                      aria-label={t("files.removeNamed", { name: file.original_name })}
                    >
                      <Trash2 aria-hidden="true" />
                    </Button>
                  )}
                  {open && (
                    <>
                      <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        disabled={busy || index === 0}
                        onClick={() => move(index, index - 1)}
                        aria-label={t("submissions.files.moveUp", { name: file.original_name })}
                      >
                        <ArrowUp aria-hidden="true" />
                      </Button>
                      <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        disabled={busy || index === submission.files.length - 1}
                        onClick={() => move(index, index + 1)}
                        aria-label={t("submissions.files.moveDown", { name: file.original_name })}
                      >
                        <ArrowDown aria-hidden="true" />
                      </Button>
                      <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        disabled={busy}
                        onClick={() => remove.mutate(file.public_id)}
                        aria-label={t("files.removeNamed", { name: file.original_name })}
                      >
                        <Trash2 aria-hidden="true" />
                      </Button>
                    </>
                  )}
                </div>
              </li>
            ))}
          </ol>
        )}
        <MutationError error={remove.error} />
      </SectionCard>

      {stale && (
        <Alert variant="destructive">
          <AlertDescription className="space-y-2">
            <p>{t("submissions.stale")}</p>
            <Button type="button" variant="outline" size="sm" onClick={onReload}>
              {t("submissions.reload")}
            </Button>
          </AlertDescription>
        </Alert>
      )}
      <MutationError error={stale ? null : (reorder.error ?? finalize.error ?? discard.error)} />

      <div className="flex flex-wrap gap-2">
        <Button
          type="button"
          disabled={busy || submission.phase !== "ready"}
          onClick={() => setConfirming(true)}
        >
          {t("submissions.submit")}
        </Button>
        <Button type="button" variant="outline" disabled={busy} onClick={() => setDiscarding(true)}>
          {t("submissions.discard")}
        </Button>
      </div>

      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        pending={finalize.isPending}
        title={t("submissions.confirm.title")}
        description={t("submissions.confirm.description", {
          files: submission.files.length,
          pages: submission.page_count ?? "—",
          order: submission.files
            .map((file, index) => `${index + 1}. ${file.original_name}`)
            .join(", "),
        })}
        confirmLabel={t("submissions.submit")}
        onConfirm={() =>
          finalize.mutate(submission.lock_version, {
            onSuccess: () => {
              setConfirming(false);
              toast.success(t("submissions.received"));
            },
            onError: () => setConfirming(false),
          })
        }
      />
      <ConfirmDialog
        open={discarding}
        onOpenChange={setDiscarding}
        pending={discard.isPending}
        destructive
        title={t("submissions.discardTitle")}
        description={t("submissions.discardDescription")}
        confirmLabel={t("submissions.discard")}
        onConfirm={() =>
          discard.mutate(undefined, {
            onSuccess: () => {
              setDiscarding(false);
              router.push(tenantWorkspacePath(slug, "student", "examinations"));
            },
            onError: () => setDiscarding(false),
          })
        }
      />
    </div>
  );
}

function Receipt({ submission, slug }: { submission: Submission; slug: string }) {
  const { t } = useLocale();
  const formatInstant = useFormatInstant();

  return (
    <div className="space-y-6">
      <Alert>
        <CheckCircle2 aria-hidden="true" />
        <AlertTitle className="flex flex-wrap items-center gap-2">
          {t("submissions.receipt.title")}
          <SubmissionStatusBadge status={submission.status} />
        </AlertTitle>
        <AlertDescription className="space-y-1">
          <p>
            {t("submissions.receipt.time", {
              time: formatInstant(submission.submitted_at, submission.schedule.timezone),
            })}
          </p>
          <p className="font-mono text-xs break-all">
            {t("submissions.receipt.reference", { reference: submission.public_id })}
          </p>
          {submission.submitted_in_grace && <p>{t("submissions.receipt.grace")}</p>}
          <p>{t("submissions.receipt.next")}</p>
        </AlertDescription>
      </Alert>
      <SectionCard
        title={t("submissions.files.title")}
        description={t("submissions.receipt.summary", {
          files: submission.file_count,
          pages: submission.page_count ?? "—",
        })}
      >
        <ol className="divide-y rounded-lg border">
          {submission.files.map((file, index) => (
            <li
              key={file.public_id}
              className="flex flex-wrap items-center justify-between gap-2 p-3"
            >
              <span className="flex min-w-0 items-center gap-2 text-sm">
                <span className="w-6 text-center font-semibold tabular-nums">{index + 1}</span>
                <span className="truncate">{file.original_name}</span>
              </span>
              {file.usable && (
                <FileOpenButtons
                  name={file.original_name}
                  mime={file.mime}
                  fetcher={(inline) =>
                    fetchMyAnswerFile(slug, submission.public_id, file.public_id, inline)
                  }
                />
              )}
            </li>
          ))}
        </ol>
      </SectionCard>
    </div>
  );
}
