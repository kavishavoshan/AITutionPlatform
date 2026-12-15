"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useState } from "react";
import {
  ArrowLeft,
  CheckCircle2,
  CircleAlert,
  LoaderCircle,
  Plus,
  Sparkles,
  Trash2,
} from "lucide-react";
import { toast } from "sonner";

import { ErrorState, LoadingState } from "@/components/common/states";
import { ConfirmDialog } from "@/components/forms/confirm-dialog";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { SectionCard } from "@/features/academics/components/student-detail-page";
import {
  useActiveTenant,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import { PageNotFoundState } from "@/features/auth/components/auth-states";
import { SchemeStatusBadge } from "@/features/exams/components/exam-badges";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import {
  useApproveScheme,
  useDiscardScheme,
  useSaveScheme,
  useScheme,
} from "@/hooks/exams/use-exams";
import { ApiError } from "@/lib/api/api-error";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { publicIdSchema } from "@/lib/auth/schemas";
import { isTenantWorkspace, tenantWorkspacePath } from "@/lib/auth/workspaces";
import { isMark } from "@/lib/marks";
import { useLocale } from "@/providers/locale-provider";
import type { AnswerDraft, SchemeDetail } from "@/types/exams";

function toDrafts(scheme: SchemeDetail): AnswerDraft[] {
  return scheme.questions.map(({ question, answer }) => ({
    question_id: question.public_id,
    canonical_answer: answer?.canonical_answer ?? "",
    accepted_alternatives: answer?.accepted_alternatives ?? [],
    allowed_marks: answer?.allowed_marks ?? ["0", question.maximum_marks],
    required_concepts: answer?.required_concepts ?? [],
    semantic_instructions: answer?.semantic_instructions ?? "",
    incorrect_guidance: answer?.incorrect_guidance ?? "",
    explanation: answer?.explanation ?? "",
    tutor_notes: answer?.tutor_notes ?? "",
    criteria: answer?.criteria ?? [],
  }));
}

/** Only questions with a model answer are saved; empty ones stay missing. */
function savedAnswers(drafts: AnswerDraft[]): AnswerDraft[] {
  return drafts.filter((draft) => draft.canonical_answer.trim() !== "");
}

function StringList({
  label,
  values,
  disabled,
  onChange,
  addLabel,
}: {
  label: string;
  values: string[];
  disabled: boolean;
  onChange: (values: string[]) => void;
  addLabel: string;
}) {
  const { t } = useLocale();

  return (
    <fieldset className="space-y-2">
      <legend className="text-sm font-medium">{label}</legend>
      {values.map((value, index) => (
        <div key={index} className="flex gap-2">
          <Input
            aria-label={`${label} ${index + 1}`}
            value={value}
            disabled={disabled}
            onChange={(event) =>
              onChange(values.map((item, i) => (i === index ? event.target.value : item)))
            }
          />
          {!disabled && (
            <Button
              type="button"
              variant="ghost"
              size="icon"
              aria-label={t("schemes.editor.removeItem")}
              onClick={() => onChange(values.filter((_, i) => i !== index))}
            >
              <Trash2 aria-hidden="true" />
            </Button>
          )}
        </div>
      ))}
      {!disabled && (
        <Button type="button" variant="outline" size="sm" onClick={() => onChange([...values, ""])}>
          <Plus aria-hidden="true" />
          {addLabel}
        </Button>
      )}
    </fieldset>
  );
}

/**
 * Comma-separated mark list. The raw text is kept while typing so commas
 * and spaces are not swallowed; the parsed list is reported on each change.
 */
function MarksInput({
  id,
  describedBy,
  marks,
  disabled,
  invalid,
  onChange,
}: {
  id: string;
  describedBy: string;
  marks: string[];
  disabled: boolean;
  invalid: boolean;
  onChange: (marks: string[]) => void;
}) {
  const [text, setText] = useState(() => marks.join(", "));

  return (
    <Input
      id={id}
      value={text}
      disabled={disabled}
      inputMode="decimal"
      aria-invalid={invalid ? true : undefined}
      aria-describedby={describedBy}
      onChange={(event) => {
        setText(event.target.value);
        onChange(
          event.target.value
            .split(",")
            .map((value) => value.trim())
            .filter((value) => value !== ""),
        );
      }}
    />
  );
}

function QuestionEditor({
  scheme,
  index,
  draft,
  disabled,
  onChange,
}: {
  scheme: SchemeDetail;
  index: number;
  draft: AnswerDraft;
  disabled: boolean;
  onChange: (draft: AnswerDraft) => void;
}) {
  const { t } = useLocale();
  const entry = scheme.questions[index];
  if (!entry) return null;
  const { question, answer } = entry;
  const set = <K extends keyof AnswerDraft>(key: K, value: AnswerDraft[K]) =>
    onChange({ ...draft, [key]: value });
  const invalidMarks = draft.allowed_marks.some((mark) => !isMark(mark));

  return (
    <SectionCard
      title={t("schemes.editor.questionTitle", {
        code: question.question_code,
        marks: question.maximum_marks,
      })}
      description={question.question_text ?? undefined}
    >
      {answer?.ai_suggested && (
        <Alert>
          <Sparkles aria-hidden="true" />
          <AlertTitle>{t("schemes.editor.aiSuggested")}</AlertTitle>
          <AlertDescription>
            <p>{t("schemes.editor.aiReview")}</p>
            {answer.ai_flags.length > 0 && (
              <ul className="mt-1 list-disc ps-5">
                {answer.ai_flags.map((flag, i) => (
                  <li key={i}>{flag}</li>
                ))}
              </ul>
            )}
          </AlertDescription>
        </Alert>
      )}
      <div className="space-y-2">
        <Label htmlFor={`answer-${question.public_id}`}>{t("schemes.editor.modelAnswer")}</Label>
        <Textarea
          id={`answer-${question.public_id}`}
          rows={3}
          lang="si"
          value={draft.canonical_answer}
          disabled={disabled}
          onChange={(event) => set("canonical_answer", event.target.value)}
        />
      </div>
      <StringList
        label={t("schemes.editor.alternatives")}
        addLabel={t("schemes.editor.addAlternative")}
        values={draft.accepted_alternatives}
        disabled={disabled}
        onChange={(values) => set("accepted_alternatives", values)}
      />
      <p className="text-xs text-muted-foreground">{t("schemes.editor.semanticHint")}</p>
      <StringList
        label={t("schemes.editor.concepts")}
        addLabel={t("schemes.editor.addConcept")}
        values={draft.required_concepts}
        disabled={disabled}
        onChange={(values) => set("required_concepts", values)}
      />
      <div className="space-y-2">
        <Label htmlFor={`marks-${question.public_id}`}>{t("schemes.editor.allowedMarks")}</Label>
        <MarksInput
          id={`marks-${question.public_id}`}
          describedBy={`marks-help-${question.public_id}`}
          marks={draft.allowed_marks}
          disabled={disabled}
          invalid={invalidMarks}
          onChange={(marks) => set("allowed_marks", marks)}
        />
        <p
          id={`marks-help-${question.public_id}`}
          className={invalidMarks ? "text-xs text-destructive" : "text-xs text-muted-foreground"}
        >
          {t("schemes.editor.allowedMarksHint", { maximum: question.maximum_marks })}
        </p>
      </div>
      {(["semantic_instructions", "incorrect_guidance", "explanation", "tutor_notes"] as const).map(
        (key) => (
          <div key={key} className="space-y-2">
            <Label htmlFor={`${key}-${question.public_id}`}>
              {t(`schemes.editor.fields.${key}`)}
            </Label>
            <Textarea
              id={`${key}-${question.public_id}`}
              rows={2}
              value={draft[key]}
              disabled={disabled}
              onChange={(event) => set(key, event.target.value)}
            />
          </div>
        ),
      )}
      <fieldset className="space-y-2">
        <legend className="text-sm font-medium">{t("schemes.editor.criteria")}</legend>
        <p className="text-xs text-muted-foreground">
          {t("schemes.editor.criteriaHint", { maximum: question.maximum_marks })}
        </p>
        {draft.criteria.map((criterion, i) => (
          <div
            key={i}
            className="grid gap-2 rounded-md border p-2 sm:grid-cols-[7rem_1fr_6rem_auto]"
          >
            <Input
              aria-label={t("schemes.editor.criterionCode")}
              value={criterion.code}
              disabled={disabled}
              onChange={(event) =>
                set(
                  "criteria",
                  draft.criteria.map((c, j) => (j === i ? { ...c, code: event.target.value } : c)),
                )
              }
            />
            <Input
              aria-label={t("schemes.editor.criterionDescription")}
              value={criterion.description}
              disabled={disabled}
              onChange={(event) =>
                set(
                  "criteria",
                  draft.criteria.map((c, j) =>
                    j === i ? { ...c, description: event.target.value } : c,
                  ),
                )
              }
            />
            <Input
              aria-label={t("schemes.editor.criterionMarks")}
              value={criterion.maximum_marks}
              disabled={disabled}
              inputMode="decimal"
              onChange={(event) =>
                set(
                  "criteria",
                  draft.criteria.map((c, j) =>
                    j === i ? { ...c, maximum_marks: event.target.value } : c,
                  ),
                )
              }
            />
            {!disabled && (
              <Button
                type="button"
                variant="ghost"
                size="icon"
                aria-label={t("schemes.editor.removeItem")}
                onClick={() =>
                  set(
                    "criteria",
                    draft.criteria.filter((_, j) => j !== i),
                  )
                }
              >
                <Trash2 aria-hidden="true" />
              </Button>
            )}
          </div>
        ))}
        {!disabled && (
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() =>
              set("criteria", [
                ...draft.criteria,
                {
                  code: `c${draft.criteria.length + 1}`,
                  description: "",
                  maximum_marks: "1",
                  required_concepts: [],
                },
              ])
            }
          >
            <Plus aria-hidden="true" />
            {t("schemes.editor.addCriterion")}
          </Button>
        )}
      </fieldset>
    </SectionCard>
  );
}

function Editor({
  scheme,
  examPublicId,
  onReload,
}: {
  scheme: SchemeDetail;
  examPublicId: string;
  onReload: () => void;
}) {
  const { t } = useLocale();
  const canApprove = useTenantPermission("marking_schemes.approve");
  const canManage = useTenantPermission("marking_schemes.manage");
  const [drafts, setDrafts] = useState<AnswerDraft[]>(() => toDrafts(scheme));
  const [dirty, setDirty] = useState(false);
  const [selected, setSelected] = useState(0);
  const [confirming, setConfirming] = useState<"approve" | "discard" | null>(null);
  const [lastConfirm, setLastConfirm] = useState<"approve" | "discard">("approve");
  const save = useSaveScheme(examPublicId, scheme.public_id);
  const approve = useApproveScheme(examPublicId, scheme.public_id);
  const discard = useDiscardScheme(examPublicId);
  const editable = scheme.editable && canManage;
  const issuesByCode = new Map<string, number>();
  scheme.issues.forEach((issue) =>
    issuesByCode.set(
      issue.question_code ?? "",
      (issuesByCode.get(issue.question_code ?? "") ?? 0) + 1,
    ),
  );
  const draft = drafts[selected];
  const conflict = save.error instanceof ApiError && save.error.code === "STALE_SCHEME";

  return (
    <div className="space-y-6">
      {scheme.ai_provider === "fake" && (
        <Alert variant="destructive">
          <AlertTitle>{t("schemes.editor.testProviderTitle")}</AlertTitle>
          <AlertDescription>{t("schemes.editor.testProviderDescription")}</AlertDescription>
        </Alert>
      )}
      {scheme.status !== "draft" && (
        <Alert>
          <CheckCircle2 aria-hidden="true" />
          <AlertTitle>
            {scheme.status === "approved"
              ? t("schemes.editor.approvedTitle")
              : t("schemes.editor.retiredTitle")}
          </AlertTitle>
          <AlertDescription>
            <p>{t("schemes.editor.readOnly")}</p>
            {scheme.content_hash && (
              <p className="font-mono text-xs break-all">
                {t("schemes.editor.hash", { hash: scheme.content_hash })}
              </p>
            )}
          </AlertDescription>
        </Alert>
      )}
      <SectionCard title={t("schemes.editor.validation")}>
        {scheme.issues.length === 0 ? (
          <p className="flex items-center gap-2 text-sm">
            <CheckCircle2
              aria-hidden="true"
              className="size-4 text-green-600 dark:text-green-400"
            />
            {t("schemes.editor.complete")}
          </p>
        ) : (
          <ul className="space-y-1 text-sm" aria-label={t("schemes.editor.validation")}>
            {scheme.issues.map((issue, i) => (
              <li key={i} className="flex items-start gap-2">
                <CircleAlert
                  aria-hidden="true"
                  className="mt-0.5 size-4 shrink-0 text-destructive"
                />
                {issue.message}
              </li>
            ))}
          </ul>
        )}
        {dirty && <p className="text-xs text-muted-foreground">{t("schemes.editor.unsaved")}</p>}
      </SectionCard>
      <div className="grid gap-6 lg:grid-cols-[14rem_1fr]">
        <nav aria-label={t("schemes.editor.questions")}>
          <ul className="flex gap-2 overflow-x-auto lg:flex-col">
            {scheme.questions.map(({ question, answer }, index) => {
              const issues = issuesByCode.get(question.question_code) ?? 0;
              return (
                <li key={question.public_id}>
                  <button
                    type="button"
                    aria-current={index === selected ? "true" : undefined}
                    onClick={() => setSelected(index)}
                    className={`flex w-full items-center justify-between gap-2 rounded-md border px-3 py-2 text-start text-sm ${index === selected ? "border-primary bg-muted" : ""}`}
                  >
                    <span>
                      {t("schemes.editor.questionShort", { code: question.question_code })}
                    </span>
                    <span className="flex items-center gap-1">
                      {answer?.ai_suggested && (
                        <Badge variant="outline">{t("schemes.editor.aiBadge")}</Badge>
                      )}
                      {issues > 0 ? (
                        <CircleAlert
                          aria-label={t("schemes.editor.hasIssues")}
                          className="size-4 text-destructive"
                        />
                      ) : (
                        <CheckCircle2
                          aria-label={t("schemes.editor.noIssues")}
                          className="size-4 text-green-600 dark:text-green-400"
                        />
                      )}
                    </span>
                  </button>
                </li>
              );
            })}
          </ul>
        </nav>
        {draft && (
          <QuestionEditor
            key={draft.question_id}
            scheme={scheme}
            index={selected}
            draft={draft}
            disabled={!editable}
            onChange={(next) => {
              setDrafts((current) => current.map((item, i) => (i === selected ? next : item)));
              setDirty(true);
            }}
          />
        )}
      </div>
      {conflict && (
        <Alert variant="destructive">
          <AlertDescription className="space-y-2">
            <p>{t("schemes.editor.conflict")}</p>
            <p>{t("schemes.editor.conflictRecovery")}</p>
            <Button type="button" variant="outline" size="sm" onClick={onReload}>
              {t("schemes.editor.reloadLatest")}
            </Button>
          </AlertDescription>
        </Alert>
      )}
      <MutationError error={conflict ? null : (save.error ?? approve.error ?? discard.error)} />
      {editable && (
        <div className="flex flex-wrap gap-2">
          <Button
            type="button"
            disabled={save.isPending || !dirty}
            onClick={() =>
              save.mutate(
                { lockVersion: scheme.lock_version, answers: savedAnswers(drafts) },
                {
                  onSuccess: () => {
                    setDirty(false);
                    toast.success(t("schemes.editor.saved"));
                  },
                },
              )
            }
          >
            {save.isPending && <LoaderCircle aria-hidden="true" className="animate-spin" />}
            {t("schemes.editor.save")}
          </Button>
          {canApprove && (
            <Button
              type="button"
              variant="outline"
              disabled={dirty || scheme.issues.length > 0 || approve.isPending}
              onClick={() => {
                setConfirming("approve");
                setLastConfirm("approve");
              }}
            >
              {t("schemes.editor.approve")}
            </Button>
          )}
          <Button
            type="button"
            variant="ghost"
            onClick={() => {
              setConfirming("discard");
              setLastConfirm("discard");
            }}
          >
            {t("schemes.editor.discard")}
          </Button>
        </div>
      )}
      {editable && canApprove && (dirty || scheme.issues.length > 0) && (
        <p className="text-xs text-muted-foreground">{t("schemes.editor.approveHint")}</p>
      )}
      <ConfirmDialog
        open={confirming !== null}
        onOpenChange={(next) => (!next ? setConfirming(null) : undefined)}
        pending={approve.isPending || discard.isPending}
        destructive={lastConfirm === "discard"}
        title={t(`schemes.editor.confirm.${lastConfirm}.title`)}
        description={t(`schemes.editor.confirm.${lastConfirm}.description`)}
        confirmLabel={
          lastConfirm === "approve" ? t("schemes.editor.approve") : t("schemes.editor.discard")
        }
        onConfirm={() => {
          if (confirming === "approve") {
            approve.mutate(scheme.lock_version, {
              onSuccess: () => {
                setConfirming(null);
                toast.success(t("schemes.editor.approved"));
              },
              onError: () => setConfirming(null),
            });
          } else if (confirming === "discard") {
            discard.mutate(scheme.public_id, {
              onSuccess: () => {
                setConfirming(null);
                toast.success(t("schemes.editor.discarded"));
                window.history.back();
              },
              onError: () => setConfirming(null),
            });
          }
        }}
      />
    </div>
  );
}

export function MarkingSchemeEditorPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string; examId: string; schemeId: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const validIds =
    publicIdSchema.safeParse(params.examId).success &&
    publicIdSchema.safeParse(params.schemeId).success;
  const scheme = useScheme(validIds ? params.examId : "", validIds ? params.schemeId : "");

  if (!context) return null;

  const examHref = `${tenantWorkspacePath(context.tenant.slug, workspace, "examinations")}/${encodeURIComponent(params.examId)}`;
  const back = (
    <Link href={examHref} className={buttonVariants({ variant: "outline" })}>
      <ArrowLeft aria-hidden="true" />
      {t("schemes.editor.back")}
    </Link>
  );

  if (!validIds || (scheme.error instanceof ApiError && scheme.error.status === 404)) {
    return (
      <PageContainer>
        <PageNotFoundState />
        {back}
      </PageContainer>
    );
  }

  if (scheme.isPending) {
    return (
      <PageContainer>
        <LoadingState message={t("schemes.loading")} />
      </PageContainer>
    );
  }

  if (scheme.isError || !scheme.data) {
    const message = getLoadErrorMessage(scheme.error);
    return (
      <PageContainer>
        <ErrorState
          message={t(message.key, message.params)}
          requestId={message.requestId}
          onRetry={() => void scheme.refetch()}
        />
      </PageContainer>
    );
  }

  const data = scheme.data;

  return (
    <PageContainer>
      <PageHeader
        title={t("schemes.versionLabel", {
          version: data.version_no,
          examVersion: data.exam_version_no,
        })}
        description={t(`schemes.source.${data.source}`)}
        actions={back}
      />
      <SchemeStatusBadge status={data.status} />
      {/* Remount on every saved version so local edits start from the server state. */}
      <Editor
        key={`${data.public_id}-${data.lock_version}-${data.status}`}
        scheme={data}
        examPublicId={params.examId}
        onReload={() => void scheme.refetch()}
      />
    </PageContainer>
  );
}
