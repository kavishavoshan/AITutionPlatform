"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { ArrowLeft } from "lucide-react";

import { ErrorState, LoadingState } from "@/components/common/states";
import { PageNotFoundState } from "@/features/auth/components/auth-states";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { buttonVariants } from "@/components/ui/button";
import { SectionCard } from "@/features/academics/components/student-detail-page";
import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import { useFormatInstant } from "@/features/exams/components/exam-badges";
import {
  FileOpenButtons,
  formatSize,
  SubmissionStatusBadge,
} from "@/features/submissions/components/submission-shared";
import { useExamSubmission } from "@/hooks/submissions/use-submissions";
import { ApiError } from "@/lib/api/api-error";
import { publicIdSchema } from "@/lib/auth/schemas";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { isTenantWorkspace, tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import { fetchStaffAnswerFile } from "@/services/tenant/submissions-service";

/** Staff view of one finalized submission (read-only; no marking in AIT-027). */
export function StaffSubmissionDetailPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const formatInstant = useFormatInstant();
  const params = useParams<{ workspace: string; examId: string; submissionId: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const valid =
    workspace !== "student" &&
    publicIdSchema.safeParse(params.examId).success &&
    publicIdSchema.safeParse(params.submissionId).success;
  const submission = useExamSubmission(
    valid ? params.examId : "",
    valid ? params.submissionId : "",
  );

  if (!context) return null;

  const rosterHref = `${tenantWorkspacePath(context.tenant.slug, workspace, "examinations")}/${encodeURIComponent(params.examId)}/submissions`;
  const back = (
    <Link href={rosterHref} className={buttonVariants({ variant: "outline" })}>
      <ArrowLeft aria-hidden="true" />
      {t("staffSubmissions.backToList")}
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
        <LoadingState message={t("staffSubmissions.loading")} />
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
        title={data.student.display_name ?? data.student.student_code}
        description={`${data.exam.title} · ${t("submissions.attempt", { attempt: data.attempt_no })}`}
        actions={back}
      />
      <SectionCard
        title={t("staffSubmissions.detail.title")}
        description={t("staffSubmissions.detail.hint")}
      >
        <dl className="grid gap-3 text-sm sm:grid-cols-2">
          <div>
            <dt className="text-muted-foreground">{t("staffSubmissions.fields.status")}</dt>
            <dd>
              <SubmissionStatusBadge status={data.status} />
            </dd>
          </div>
          <div>
            <dt className="text-muted-foreground">{t("staffSubmissions.fields.submittedAt")}</dt>
            <dd>
              {formatInstant(data.submitted_at, data.schedule.timezone)}
              {data.submitted_in_grace && ` (${t("staffSubmissions.grace")})`}
            </dd>
          </div>
          <div>
            <dt className="text-muted-foreground">{t("staffSubmissions.fields.studentCode")}</dt>
            <dd>{data.student.student_code}</dd>
          </div>
          <div>
            <dt className="text-muted-foreground">{t("staffSubmissions.fields.version")}</dt>
            <dd>{data.exam_version_no ?? "—"}</dd>
          </div>
          <div className="sm:col-span-2">
            <dt className="text-muted-foreground">{t("staffSubmissions.fields.manifest")}</dt>
            <dd className="font-mono text-xs break-all">{data.manifest_hash ?? "—"}</dd>
          </div>
          <div className="sm:col-span-2">
            <dt className="text-muted-foreground">{t("staffSubmissions.fields.rubric")}</dt>
            <dd className="font-mono text-xs break-all">{data.rubric_hash ?? "—"}</dd>
          </div>
        </dl>
      </SectionCard>
      <SectionCard
        title={t("submissions.files.title")}
        description={t("submissions.receipt.summary", {
          files: data.file_count,
          pages: data.page_count ?? "—",
        })}
      >
        <ol className="divide-y rounded-lg border">
          {data.files.map((file, index) => (
            <li
              key={file.public_id}
              className="flex flex-wrap items-center justify-between gap-2 p-3"
            >
              <span className="flex min-w-0 items-center gap-2 text-sm">
                <span className="w-6 text-center font-semibold tabular-nums">{index + 1}</span>
                <span className="truncate">{file.original_name}</span>
                <span className="text-xs text-muted-foreground">
                  {formatSize(file.size_bytes)}
                  {file.page_count !== null && ` · ${t("files.pages", { count: file.page_count })}`}
                </span>
              </span>
              {file.usable && (
                <FileOpenButtons
                  name={file.original_name}
                  mime={file.mime}
                  fetcher={(inline) =>
                    fetchStaffAnswerFile(
                      context.tenant.slug,
                      params.examId,
                      data.public_id,
                      file.public_id,
                      inline,
                    )
                  }
                />
              )}
            </li>
          ))}
        </ol>
      </SectionCard>
    </PageContainer>
  );
}
