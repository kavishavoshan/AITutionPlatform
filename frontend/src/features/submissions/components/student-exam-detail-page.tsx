"use client";

import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ArrowLeft, FileText, LoaderCircle } from "lucide-react";

import { ErrorState, LoadingState } from "@/components/common/states";
import { PageNotFoundState } from "@/features/auth/components/auth-states";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button, buttonVariants } from "@/components/ui/button";
import { SectionCard } from "@/features/academics/components/student-detail-page";
import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import { useFormatInstant } from "@/features/exams/components/exam-badges";
import {
  AvailabilityBadge,
  FileOpenButtons,
  formatSize,
  SubmissionStatusBadge,
} from "@/features/submissions/components/submission-shared";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { useMyExam, useStartSubmission } from "@/hooks/submissions/use-submissions";
import { ApiError } from "@/lib/api/api-error";
import { publicIdSchema } from "@/lib/auth/schemas";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import { fetchQuestionPaper } from "@/services/tenant/submissions-service";
import type { StudentExamDetail } from "@/types/submissions";

const MIME_LABELS: Record<string, string> = {
  "application/pdf": "PDF",
  "image/jpeg": "JPEG",
  "image/png": "PNG",
  "image/webp": "WebP",
};

/** /student/examinations/[examId] (AIT-026). */
export function StudentExamDetailPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const params = useParams<{ examId: string }>();
  const valid = publicIdSchema.safeParse(params.examId).success;
  const exam = useMyExam(valid ? params.examId : "");

  if (!context) return null;

  const back = (
    <Link
      href={tenantWorkspacePath(context.tenant.slug, "student", "examinations")}
      className={buttonVariants({ variant: "outline" })}
    >
      <ArrowLeft aria-hidden="true" />
      {t("studentExams.back")}
    </Link>
  );

  if (!valid || (exam.error instanceof ApiError && exam.error.status === 404)) {
    return (
      <PageContainer>
        <PageNotFoundState />
        {back}
      </PageContainer>
    );
  }

  if (exam.isPending) {
    return (
      <PageContainer>
        <LoadingState message={t("studentExams.loading")} />
      </PageContainer>
    );
  }

  if (exam.isError || !exam.data) {
    const message = getLoadErrorMessage(exam.error);
    return (
      <PageContainer>
        <ErrorState
          message={t(message.key, message.params)}
          requestId={message.requestId}
          onRetry={() => void exam.refetch()}
        />
      </PageContainer>
    );
  }

  return (
    <PageContainer>
      <PageHeader
        title={exam.data.title}
        description={`${exam.data.class.subject.name} · ${exam.data.class.name}`}
        actions={back}
      />
      <Detail exam={exam.data} slug={context.tenant.slug} />
    </PageContainer>
  );
}

function Detail({ exam, slug }: { exam: StudentExamDetail; slug: string }) {
  const { t } = useLocale();
  const router = useRouter();
  const formatInstant = useFormatInstant();
  const start = useStartSubmission(exam.public_id);
  const submissionsBase = tenantWorkspacePath(slug, "student", "submissions");
  const draft = exam.my_submission?.draft ?? null;
  const latest = exam.my_submission?.latest ?? null;

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center gap-2">
        <AvailabilityBadge availability={exam.availability} />
        <SubmissionStatusBadge status={exam.my_submission?.state ?? "not_started"} />
      </div>
      {!exam.enrolled && (
        <Alert>
          <AlertDescription>{t("studentExams.notEnrolled")}</AlertDescription>
        </Alert>
      )}

      <SectionCard
        title={t("studentExams.sections.schedule")}
        description={t("studentExams.serverTime")}
      >
        <dl className="grid gap-3 text-sm sm:grid-cols-3">
          <div>
            <dt className="text-muted-foreground">{t("studentExams.fields.opens")}</dt>
            <dd>{formatInstant(exam.opens_at, exam.timezone)}</dd>
          </div>
          <div>
            <dt className="text-muted-foreground">{t("studentExams.fields.deadline")}</dt>
            <dd>{formatInstant(exam.effective_close_at, exam.timezone)}</dd>
          </div>
          <div>
            <dt className="text-muted-foreground">{t("studentExams.fields.marks")}</dt>
            <dd>{exam.maximum_marks ?? "—"}</dd>
          </div>
        </dl>
      </SectionCard>

      {(exam.instructions || exam.questions.length > 0) && (
        <SectionCard
          title={t("studentExams.sections.paper")}
          description={t("studentExams.paperHint")}
        >
          {exam.instructions && <p className="text-sm whitespace-pre-line">{exam.instructions}</p>}
          {exam.questions.length > 0 && (
            <ol className="divide-y rounded-lg border text-sm">
              {exam.questions.map((question) => (
                <li key={question.public_id} className="flex justify-between gap-3 p-3">
                  <span>
                    <span className="font-medium">{question.question_code}</span>
                    {question.question_text ? ` · ${question.question_text}` : ""}
                  </span>
                  <span className="shrink-0 text-muted-foreground">
                    {t("studentExams.marks", { marks: question.maximum_marks })}
                  </span>
                </li>
              ))}
            </ol>
          )}
        </SectionCard>
      )}

      <SectionCard
        title={t("studentExams.sections.questionPaper")}
        description={t("studentExams.questionPaperHint")}
      >
        {exam.question_papers.length === 0 ? (
          <p className="text-sm text-muted-foreground">
            {exam.availability === "upcoming"
              ? t("studentExams.paperAfterOpening")
              : t("studentExams.noPaper")}
          </p>
        ) : (
          <ul className="divide-y rounded-lg border">
            {exam.question_papers.map((file) => (
              <li
                key={file.public_id}
                className="flex flex-wrap items-center justify-between gap-2 p-3"
              >
                <span className="flex min-w-0 items-center gap-2 text-sm">
                  <FileText aria-hidden="true" className="size-4 shrink-0 text-muted-foreground" />
                  <span className="truncate">{file.original_name}</span>
                  <span className="text-xs text-muted-foreground">
                    {formatSize(file.size_bytes)}
                  </span>
                </span>
                <FileOpenButtons
                  name={file.original_name}
                  mime={file.mime}
                  fetcher={(inline) =>
                    fetchQuestionPaper(slug, exam.public_id, file.public_id, inline)
                  }
                />
              </li>
            ))}
          </ul>
        )}
      </SectionCard>

      <SectionCard
        title={t("studentExams.sections.requirements")}
        description={t("studentExams.requirementsHint")}
      >
        <ul className="list-disc space-y-1 pl-5 text-sm">
          <li>
            {t("studentExams.requirements.formats", {
              formats: exam.requirements.allowed_mime_types
                .map((mime) => MIME_LABELS[mime] ?? mime)
                .join(", "),
            })}
          </li>
          <li>
            {t("studentExams.requirements.fileSize", { size: exam.requirements.max_file_size_mb })}
          </li>
          <li>
            {t("studentExams.requirements.totals", {
              files: exam.requirements.max_files,
              size: exam.requirements.max_total_mb,
              pages: exam.requirements.max_pages,
            })}
          </li>
          <li>
            {t("studentExams.requirements.grace", {
              minutes: exam.requirements.finalize_grace_minutes,
            })}
          </li>
          <li>
            {t("studentExams.requirements.attempts", {
              used: exam.attempts.used,
              allowed: exam.attempts.allowed,
            })}
          </li>
        </ul>
        <div className="flex flex-wrap gap-2">
          {draft ? (
            <Link
              href={`${submissionsBase}/${encodeURIComponent(draft)}`}
              className={buttonVariants()}
            >
              {t("studentExams.continueDraft")}
            </Link>
          ) : (
            exam.can_start && (
              <Button
                type="button"
                disabled={start.isPending}
                onClick={() =>
                  start.mutate(undefined, {
                    onSuccess: (submission) =>
                      router.push(`${submissionsBase}/${encodeURIComponent(submission.public_id)}`),
                  })
                }
              >
                {start.isPending && <LoaderCircle aria-hidden="true" className="animate-spin" />}
                {exam.attempts.used > 0 ? t("studentExams.resubmit") : t("studentExams.start")}
              </Button>
            )
          )}
          {latest && (
            <Link
              href={`${submissionsBase}/${encodeURIComponent(latest.public_id)}`}
              className={buttonVariants({ variant: "outline" })}
            >
              {t("studentExams.viewSubmission")}
            </Link>
          )}
        </div>
        <MutationError error={start.error} />
      </SectionCard>
    </div>
  );
}
