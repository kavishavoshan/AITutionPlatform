"use client";

import { useFieldArray, useForm, useWatch } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { ArrowDown, ArrowUp, LoaderCircle, Plus, Trash2 } from "lucide-react";
import { toast } from "sonner";

import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { SectionCard } from "@/features/academics/components/student-detail-page";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { useFieldError } from "@/features/tenant-admin/components/use-field-error";
import { useSaveQuestions } from "@/hooks/exams/use-exams";
import { questionsFormSchema } from "@/lib/exams/schemas";
import { compareMarks, isMark, sumMarks } from "@/lib/marks";
import { useLocale } from "@/providers/locale-provider";
import type { ExamDetail, QuestionsFormValues, QuestionsInput } from "@/types/exams";

/**
 * Edits the ordered question list of the current draft version. Existing
 * questions keep their identity (public_id) so marking scheme entries stay
 * attached. Totals are exact (thousandths), never floating point.
 */
export function QuestionsEditor({ exam }: { exam: ExamDetail }) {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const version = exam.current_version;
  const editable = version.editable;
  const mutation = useSaveQuestions(exam.public_id);

  const form = useForm<QuestionsFormValues, unknown, QuestionsInput>({
    resolver: zodResolver(questionsFormSchema),
    values: {
      questions: version.questions.map((question) => ({
        public_id: question.public_id,
        question_code: question.question_code,
        question_text: question.question_text ?? "",
        instructions: question.instructions ?? "",
        maximum_marks: question.maximum_marks,
      })),
    },
  });
  const { fields, append, remove, move } = useFieldArray({
    control: form.control,
    name: "questions",
  });
  const watched = useWatch({ control: form.control, name: "questions" }) ?? [];
  const total = sumMarks(watched.map((question) => question.maximum_marks.trim()).filter(isMark));
  const matches = compareMarks(total, version.maximum_marks) === 0;
  const errors = form.formState.errors.questions;

  return (
    <SectionCard
      title={t("exams.questions.title")}
      description={editable ? t("exams.questions.hint") : t("exams.questions.locked")}
    >
      <form
        noValidate
        className="space-y-4"
        onSubmit={form.handleSubmit((input) =>
          mutation.mutate(input, { onSuccess: () => toast.success(t("exams.questions.saved")) }),
        )}
      >
        <p
          aria-live="polite"
          className={matches ? "text-sm text-muted-foreground" : "text-sm text-destructive"}
        >
          {t("exams.questions.total", { total, maximum: version.maximum_marks })}
        </p>
        {fields.length === 0 && (
          <p className="text-sm text-muted-foreground">{t("exams.questions.none")}</p>
        )}
        <ol className="space-y-3">
          {fields.map((field, index) => {
            const rowErrors = errors?.[index];
            const codeId = `question-code-${field.id}`;
            const marksId = `question-marks-${field.id}`;
            const textId = `question-text-${field.id}`;

            return (
              <li
                key={field.id}
                className="space-y-2 rounded-lg border p-3"
                aria-label={t("exams.questions.row", { number: index + 1 })}
              >
                <div className="grid gap-2 sm:grid-cols-[8rem_8rem_1fr_auto]">
                  <div className="space-y-1">
                    <Label htmlFor={codeId}>{t("exams.questions.code")}</Label>
                    <Input
                      id={codeId}
                      disabled={!editable}
                      autoComplete="off"
                      aria-invalid={rowErrors?.question_code ? true : undefined}
                      {...form.register(`questions.${index}.question_code`)}
                    />
                    {rowErrors?.question_code && (
                      <p className="text-xs text-destructive">
                        {fieldError(rowErrors.question_code.message)}
                      </p>
                    )}
                  </div>
                  <div className="space-y-1">
                    <Label htmlFor={marksId}>{t("exams.questions.marks")}</Label>
                    <Input
                      id={marksId}
                      disabled={!editable}
                      inputMode="decimal"
                      autoComplete="off"
                      aria-invalid={rowErrors?.maximum_marks ? true : undefined}
                      {...form.register(`questions.${index}.maximum_marks`)}
                    />
                    {rowErrors?.maximum_marks && (
                      <p className="text-xs text-destructive">
                        {fieldError(rowErrors.maximum_marks.message)}
                      </p>
                    )}
                  </div>
                  <div className="space-y-1">
                    <Label htmlFor={textId}>{t("exams.questions.text")}</Label>
                    <Textarea
                      id={textId}
                      rows={1}
                      disabled={!editable}
                      {...form.register(`questions.${index}.question_text`)}
                    />
                  </div>
                  {editable && (
                    <div className="flex items-end gap-1">
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        disabled={index === 0}
                        onClick={() => move(index, index - 1)}
                        aria-label={t("exams.questions.moveUp")}
                      >
                        <ArrowUp aria-hidden="true" />
                      </Button>
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        disabled={index === fields.length - 1}
                        onClick={() => move(index, index + 1)}
                        aria-label={t("exams.questions.moveDown")}
                      >
                        <ArrowDown aria-hidden="true" />
                      </Button>
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        onClick={() => remove(index)}
                        aria-label={t("exams.questions.remove")}
                      >
                        <Trash2 aria-hidden="true" />
                      </Button>
                    </div>
                  )}
                </div>
              </li>
            );
          })}
        </ol>
        <MutationError error={mutation.error} />
        {editable && (
          <div className="flex flex-wrap gap-2">
            <Button
              type="button"
              variant="outline"
              onClick={() =>
                append({
                  public_id: null,
                  question_code: String(fields.length + 1),
                  question_text: "",
                  instructions: "",
                  maximum_marks: "",
                })
              }
            >
              <Plus aria-hidden="true" />
              {t("exams.questions.add")}
            </Button>
            <Button type="submit" disabled={mutation.isPending}>
              {mutation.isPending && (
                <LoaderCircle
                  aria-hidden="true"
                  className="animate-spin motion-reduce:animate-none"
                />
              )}
              {t("exams.questions.save")}
            </Button>
          </div>
        )}
      </form>
    </SectionCard>
  );
}
