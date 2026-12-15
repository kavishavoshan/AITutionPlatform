"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { ArrowLeft, CheckCircle2, CircleAlert, LoaderCircle } from "lucide-react";
import { toast } from "sonner";

import { ErrorState, LoadingState } from "@/components/common/states";
import { ConfirmDialog } from "@/components/forms/confirm-dialog";
import { FormField } from "@/components/forms/form-field";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Button, buttonVariants } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { SectionCard } from "@/features/academics/components/student-detail-page";
import {
  useActiveTenant,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import { PageNotFoundState } from "@/features/auth/components/auth-states";
import { ExamFilesCard } from "@/features/exams/components/exam-files-card";
import { ExamStatusBadge, useFormatInstant } from "@/features/exams/components/exam-badges";
import { MarkingSchemesCard } from "@/features/exams/components/marking-schemes-card";
import { QuestionsEditor } from "@/features/exams/components/questions-editor";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { useFieldError } from "@/features/tenant-admin/components/use-field-error";
import {
  useExam,
  useExamTransition,
  useUpdateExam,
  useUpdateExamVersion,
} from "@/hooks/exams/use-exams";
import { ApiError } from "@/lib/api/api-error";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { publicIdSchema } from "@/lib/auth/schemas";
import { isTenantWorkspace, tenantWorkspacePath } from "@/lib/auth/workspaces";
import { examDetailsFormSchema } from "@/lib/exams/schemas";
import { isPositiveMark } from "@/lib/marks";
import type { TranslationKey } from "@/lib/i18n/messages/en";
import { useLocale } from "@/providers/locale-provider";
import type { ExamDetail, ExamDetailsFormValues, ExamTransition } from "@/types/exams";

/** Transitions available from each status (the backend enforces them). */
const TRANSITIONS: Record<ExamDetail["status"], ExamTransition[]> = {
  draft: ["mark-ready", "archive"],
  ready: ["publish", "revise", "archive"],
  published: ["close"],
  closed: ["archive"],
  archived: [],
};

const READINESS_LABELS: Record<string, TranslationKey> = {
  QUESTIONS_PRESENT: "exams.readiness.codes.QUESTIONS_PRESENT",
  MARKS_CONSISTENT: "exams.readiness.codes.MARKS_CONSISTENT",
  QUESTION_PAPER_PRESENT: "exams.readiness.codes.QUESTION_PAPER_PRESENT",
  MODEL_ANSWER_PRESENT: "exams.readiness.codes.MODEL_ANSWER_PRESENT",
  FILES_VALIDATED: "exams.readiness.codes.FILES_VALIDATED",
  MARKING_SCHEME_APPROVED: "exams.readiness.codes.MARKING_SCHEME_APPROVED",
  CLASS_ACTIVE: "exams.readiness.codes.CLASS_ACTIVE",
  TUTOR_ELIGIBLE: "exams.readiness.codes.TUTOR_ELIGIBLE",
  SCHEDULE_SET: "exams.readiness.codes.SCHEDULE_SET",
  STUDENTS_ENROLLED: "exams.readiness.codes.STUDENTS_ENROLLED",
};

function ReadinessCard({ exam }: { exam: ExamDetail }) {
  const { t } = useLocale();

  return (
    <SectionCard title={t("exams.readiness.title")} description={t("exams.readiness.hint")}>
      <ul className="space-y-2" aria-label={t("exams.readiness.title")}>
        {exam.readiness.map((check) => (
          <li key={check.code} className="flex items-start gap-2 text-sm">
            {check.passed ? (
              <CheckCircle2
                aria-hidden="true"
                className="mt-0.5 size-4 shrink-0 text-green-600 dark:text-green-400"
              />
            ) : (
              <CircleAlert aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-destructive" />
            )}
            <span>
              <span className="sr-only">
                {check.passed ? t("exams.readiness.passed") : t("exams.readiness.failed")}:{" "}
              </span>
              {check.passed
                ? READINESS_LABELS[check.code]
                  ? t(READINESS_LABELS[check.code]!)
                  : check.code
                : check.message}
            </span>
          </li>
        ))}
      </ul>
    </SectionCard>
  );
}

function LifecycleActions({ exam }: { exam: ExamDetail }) {
  const { t } = useLocale();
  const mutation = useExamTransition(exam.public_id);
  const [pending, setPending] = useState<ExamTransition | null>(null);
  const [lastAction, setLastAction] = useState<ExamTransition>("mark-ready");
  const actions = TRANSITIONS[exam.status].filter(
    (action) => action !== "revise" || exam.current_version.frozen_at !== null,
  );
  const reviseDraft =
    exam.status === "draft" &&
    !exam.current_version.editable &&
    exam.current_version.frozen_at === null;

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap gap-2">
        {[...actions, ...(reviseDraft ? (["revise"] as const) : [])].map((action) => (
          <Button
            key={action}
            type="button"
            variant={action === "archive" || action === "close" ? "outline" : "default"}
            onClick={() => {
              setPending(action);
              setLastAction(action);
            }}
          >
            {t(`exams.actions.${action}`)}
          </Button>
        ))}
      </div>
      <MutationError error={mutation.error} />
      <ConfirmDialog
        open={pending !== null}
        onOpenChange={(next) => (!next ? setPending(null) : undefined)}
        pending={mutation.isPending}
        destructive={lastAction === "archive" || lastAction === "close"}
        title={t(`exams.confirm.${lastAction}.title`)}
        description={t(`exams.confirm.${lastAction}.description`)}
        confirmLabel={t(`exams.actions.${lastAction}`)}
        onConfirm={() => {
          if (!pending) return;
          mutation.mutate(pending, {
            onSuccess: () => {
              setPending(null);
              toast.success(t("exams.actions.done"));
            },
            onError: () => setPending(null),
          });
        }}
      />
    </div>
  );
}

function DetailsCard({ exam, canManage }: { exam: ExamDetail; canManage: boolean }) {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const formatInstant = useFormatInstant();
  const update = useUpdateExam(exam.public_id);
  const updateVersion = useUpdateExamVersion(exam.public_id);
  const editable = canManage && (exam.status === "draft" || exam.status === "ready");
  const [maximum, setMaximum] = useState(exam.current_version.maximum_marks);
  const form = useForm<ExamDetailsFormValues>({
    resolver: zodResolver(examDetailsFormSchema),
    values: {
      title: exam.title,
      description: exam.description ?? "",
      opens_at_local: exam.opens_at_local ?? "",
      closes_at_local: exam.closes_at_local ?? "",
    },
  });
  const errors = form.formState.errors;

  return (
    <SectionCard
      title={t("exams.details.title")}
      description={t("exams.details.timezone", { timezone: exam.timezone })}
    >
      <form
        noValidate
        className="space-y-4"
        onSubmit={form.handleSubmit((input) =>
          update.mutate(input, { onSuccess: () => toast.success(t("exams.details.saved")) }),
        )}
      >
        <fieldset disabled={!editable || update.isPending} className="space-y-4">
          <FormField label={t("exams.fields.title")} error={fieldError(errors.title?.message)}>
            {(control) => <Input {...control} {...form.register("title")} />}
          </FormField>
          <div className="grid gap-4 sm:grid-cols-2">
            <FormField
              label={t("exams.fields.opensAt")}
              error={fieldError(errors.opens_at_local?.message)}
            >
              {(control) => (
                <Input {...control} type="datetime-local" {...form.register("opens_at_local")} />
              )}
            </FormField>
            <FormField
              label={t("exams.fields.closesAt")}
              error={fieldError(errors.closes_at_local?.message)}
            >
              {(control) => (
                <Input {...control} type="datetime-local" {...form.register("closes_at_local")} />
              )}
            </FormField>
          </div>
          <FormField label={t("exams.fields.description")}>
            {(control) => <Textarea {...control} rows={2} {...form.register("description")} />}
          </FormField>
        </fieldset>
        <MutationError error={update.error} />
        {editable && (
          <Button type="submit" disabled={update.isPending || !form.formState.isDirty}>
            {update.isPending && <LoaderCircle aria-hidden="true" className="animate-spin" />}
            {t("common.save")}
          </Button>
        )}
      </form>
      <dl className="grid gap-3 text-sm sm:grid-cols-2">
        <div>
          <dt className="text-muted-foreground">{t("exams.fields.class")}</dt>
          <dd>{exam.class.name}</dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("exams.fields.version")}</dt>
          <dd>{t("exams.versionValue", { version: exam.current_version.version_no })}</dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("exams.fields.opensAt")}</dt>
          <dd>{formatInstant(exam.opens_at, exam.timezone)}</dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("exams.fields.closesAt")}</dt>
          <dd>{formatInstant(exam.closes_at, exam.timezone)}</dd>
        </div>
      </dl>
      <div className="space-y-2 border-t pt-4">
        <label htmlFor="exam-maximum" className="text-sm font-medium">
          {t("exams.fields.maximumMarks")}
        </label>
        <div className="flex gap-2">
          <Input
            id="exam-maximum"
            className="max-w-32"
            inputMode="decimal"
            value={maximum}
            disabled={!canManage || !exam.current_version.editable || updateVersion.isPending}
            aria-invalid={isPositiveMark(maximum) ? undefined : true}
            onChange={(event) => setMaximum(event.target.value.trim())}
          />
          {canManage && exam.current_version.editable && (
            <Button
              type="button"
              variant="outline"
              disabled={
                !isPositiveMark(maximum) ||
                maximum === exam.current_version.maximum_marks ||
                updateVersion.isPending
              }
              onClick={() =>
                updateVersion.mutate(
                  { maximum_marks: maximum, instructions: exam.current_version.instructions ?? "" },
                  { onSuccess: () => toast.success(t("exams.details.saved")) },
                )
              }
            >
              {t("common.save")}
            </Button>
          )}
        </div>
        <MutationError error={updateVersion.error} />
      </div>
    </SectionCard>
  );
}

export function ExamDetailPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string; examId: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const validId = publicIdSchema.safeParse(params.examId).success;
  const canManage = useTenantPermission("examinations.manage");
  const canViewSubmissions = useTenantPermission("submissions.view");
  const exam = useExam(validId ? params.examId : "");

  if (!context) return null;

  const base = tenantWorkspacePath(context.tenant.slug, workspace, "examinations");
  const back = (
    <Link href={base} className={buttonVariants({ variant: "outline" })}>
      <ArrowLeft aria-hidden="true" />
      {t("exams.back")}
    </Link>
  );

  if (!validId || (exam.error instanceof ApiError && exam.error.status === 404)) {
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
        <LoadingState message={t("exams.loading")} />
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

  const data = exam.data;
  const schemeHref = (schemeId: string) =>
    `${base}/${encodeURIComponent(data.public_id)}/marking-schemes/${encodeURIComponent(schemeId)}`;

  return (
    <PageContainer>
      <PageHeader
        title={data.title}
        description={`${data.class.name} · ${t("exams.versionValue", { version: data.current_version.version_no })}`}
        actions={back}
      />
      <div className="flex flex-wrap items-center gap-3">
        <ExamStatusBadge status={data.status} />
        {canManage && <LifecycleActions exam={data} />}
        {canViewSubmissions && ["published", "closed", "archived"].includes(data.status) && (
          <Link
            href={`${base}/${encodeURIComponent(data.public_id)}/submissions`}
            className={buttonVariants({ variant: "outline", size: "sm" })}
          >
            {t("staffSubmissions.open")}
          </Link>
        )}
      </div>
      {data.status === "published" && (
        <p className="text-sm text-muted-foreground">{t("exams.publishedNotice")}</p>
      )}
      <div className="grid gap-6 lg:grid-cols-2">
        <DetailsCard
          key={`${data.current_version.public_id}-${data.current_version.maximum_marks}`}
          exam={data}
          canManage={canManage}
        />
        <ReadinessCard exam={data} />
      </div>
      <QuestionsEditor
        key={`${data.current_version.public_id}-${data.current_version.questions.length}`}
        exam={data}
      />
      <div className="grid gap-6 lg:grid-cols-2">
        <ExamFilesCard exam={data} canManage={canManage} />
        <MarkingSchemesCard exam={data} schemeHref={schemeHref} />
      </div>
    </PageContainer>
  );
}
