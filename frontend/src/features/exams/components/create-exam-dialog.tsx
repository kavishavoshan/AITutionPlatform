"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { LoaderCircle, Plus } from "lucide-react";
import { toast } from "sonner";

import { FormField } from "@/components/forms/form-field";
import { NativeSelect } from "@/components/forms/native-select";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { useFieldError } from "@/features/tenant-admin/components/use-field-error";
import { useClasses } from "@/hooks/academics/use-academics";
import { useCreateExam } from "@/hooks/exams/use-exams";
import { createExamFormSchema } from "@/lib/exams/schemas";
import { useLocale } from "@/providers/locale-provider";
import type { CreateExamFormValues, CreateExamInput } from "@/types/exams";

const EMPTY: CreateExamFormValues = {
  class_id: "",
  title: "",
  description: "",
  instructions: "",
  maximum_marks: "",
  opens_at_local: "",
  closes_at_local: "",
};

/**
 * Creates a draft examination for a class the user may manage. Times are
 * entered in the tuition business's time zone and stored as UTC.
 */
export function CreateExamDialog({ detailHref }: { detailHref: (examPublicId: string) => string }) {
  const { t } = useLocale();
  const router = useRouter();
  const fieldError = useFieldError();
  const [open, setOpen] = useState(false);
  const mutation = useCreateExam();
  const classes = useClasses({ search: "", status: "active", subjectId: "", page: 1 });
  const form = useForm<CreateExamFormValues, unknown, CreateExamInput>({
    resolver: zodResolver(createExamFormSchema),
    defaultValues: EMPTY,
  });
  const errors = form.formState.errors;

  const close = () => {
    setOpen(false);
    form.reset(EMPTY);
    mutation.reset();
  };

  const field = (
    name: keyof CreateExamFormValues,
    label: string,
    type = "text",
    description?: string,
  ) => (
    <FormField label={label} description={description} error={fieldError(errors[name]?.message)}>
      {(control) => <Input {...control} type={type} autoComplete="off" {...form.register(name)} />}
    </FormField>
  );

  return (
    <>
      <Button type="button" onClick={() => setOpen(true)}>
        <Plus aria-hidden="true" />
        {t("exams.create.open")}
      </Button>
      <Dialog
        open={open}
        onOpenChange={(next) => (!next && !mutation.isPending ? close() : undefined)}
      >
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{t("exams.create.title")}</DialogTitle>
            <DialogDescription>{t("exams.create.description")}</DialogDescription>
          </DialogHeader>
          <form
            noValidate
            className="space-y-4"
            onSubmit={form.handleSubmit((input) =>
              mutation.mutate(input, {
                onSuccess: (exam) => {
                  toast.success(t("exams.create.created"));
                  close();
                  router.push(detailHref(exam.public_id));
                },
              }),
            )}
          >
            <fieldset disabled={mutation.isPending} className="space-y-4">
              <FormField
                label={t("exams.fields.class")}
                error={fieldError(errors.class_id?.message)}
              >
                {(control) => (
                  <NativeSelect {...control} {...form.register("class_id")}>
                    <option value="">{t("exams.create.chooseClass")}</option>
                    {(classes.data?.classes ?? []).map((classroom) => (
                      <option key={classroom.public_id} value={classroom.public_id}>
                        {classroom.name} ({classroom.code})
                      </option>
                    ))}
                  </NativeSelect>
                )}
              </FormField>
              {field("title", t("exams.fields.title"))}
              {field(
                "maximum_marks",
                t("exams.fields.maximumMarks"),
                "text",
                t("exams.create.marksHint"),
              )}
              <div className="grid gap-4 sm:grid-cols-2">
                {field("opens_at_local", t("exams.fields.opensAt"), "datetime-local")}
                {field("closes_at_local", t("exams.fields.closesAt"), "datetime-local")}
              </div>
              <p className="text-xs text-muted-foreground">{t("exams.create.timezoneHint")}</p>
              <FormField label={t("exams.fields.description")}>
                {(control) => <Textarea {...control} rows={2} {...form.register("description")} />}
              </FormField>
              <FormField label={t("exams.fields.instructions")}>
                {(control) => <Textarea {...control} rows={3} {...form.register("instructions")} />}
              </FormField>
            </fieldset>
            <MutationError error={mutation.error} />
            <DialogFooter>
              <Button type="button" variant="outline" disabled={mutation.isPending} onClick={close}>
                {t("common.cancel")}
              </Button>
              <Button type="submit" disabled={mutation.isPending}>
                {mutation.isPending && (
                  <LoaderCircle
                    aria-hidden="true"
                    className="animate-spin motion-reduce:animate-none"
                  />
                )}
                {t("exams.create.submit")}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </>
  );
}
