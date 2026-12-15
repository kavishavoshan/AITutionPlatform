"use client";

import { Controller, useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { LoaderCircle } from "lucide-react";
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
import { useSaveClass, useSubjects } from "@/hooks/academics/use-academics";
import { useTenantUsers } from "@/hooks/tenant-admin/use-tenant-users";
import { classFormSchema } from "@/lib/academics/schemas";
import { useLocale } from "@/providers/locale-provider";
import type { ClassFormValues, ClassInput, Classroom } from "@/types/academics";

/** Lists up to 100 active subjects; Phase 1 tenants have only a handful. */
const SUBJECT_OPTIONS_PAGE_SIZE = 100;

/**
 * Active tutors for assignment pickers. Eligibility (active tutor role in
 * this tenant) is enforced again by the backend.
 */
export function useActiveTutorOptions(enabled: boolean) {
  const tutors = useTenantUsers({ search: "", role: "tutor", status: "active", page: 1 }, enabled);

  return {
    ...tutors,
    options: (tutors.data?.users ?? []).filter(
      (user) => user.account_status === "active" && !user.roles.includes("student"),
    ),
  };
}

/**
 * Creates or edits a class. The tutor can be chosen at creation; later
 * changes use the dedicated tutor assignment (audited separately).
 */
export function ClassFormDialog({
  classroom,
  open,
  onOpenChange,
  onSaved,
}: {
  classroom: Classroom | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onSaved?: (classroom: Classroom) => void;
}) {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const mutation = useSaveClass(classroom?.public_id ?? null);
  const subjects = useSubjects(
    { search: "", status: "active", page: 1 },
    open,
    SUBJECT_OPTIONS_PAGE_SIZE,
  );
  const tutors = useActiveTutorOptions(open && classroom === null);

  const form = useForm<ClassFormValues, unknown, ClassInput>({
    resolver: zodResolver(classFormSchema),
    values: {
      subject_id: classroom?.subject.public_id ?? "",
      code: classroom?.code ?? "",
      name: classroom?.name ?? "",
      academic_year: classroom?.academic_year ?? new Date().getFullYear(),
      grade_level: classroom?.grade_level ?? "",
      description: classroom?.description ?? "",
      tutor_membership_id: "",
    },
  });
  const errors = form.formState.errors;

  const subjectOptions = subjects.data?.subjects ?? [];
  const includesCurrent =
    !classroom ||
    subjectOptions.some((subject) => subject.public_id === classroom.subject.public_id);

  const close = () => {
    mutation.reset();
    form.reset();
    onOpenChange(false);
  };

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!next && !mutation.isPending) close();
      }}
    >
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>
            {classroom ? t("classes.form.editTitle") : t("classes.form.createTitle")}
          </DialogTitle>
          <DialogDescription>{t("classes.form.description")}</DialogDescription>
        </DialogHeader>
        <form
          noValidate
          className="space-y-4"
          onSubmit={form.handleSubmit((input) =>
            mutation.mutate(input, {
              onSuccess: (saved) => {
                toast.success(classroom ? t("classes.saved") : t("classes.created"));
                close();
                onSaved?.(saved);
              },
            }),
          )}
        >
          <fieldset disabled={mutation.isPending} className="space-y-4">
            <FormField
              label={t("classes.fields.subject")}
              error={fieldError(errors.subject_id?.message)}
            >
              {(control) => (
                <NativeSelect {...control} {...form.register("subject_id")}>
                  <option value="">{t("classes.form.chooseSubject")}</option>
                  {!includesCurrent && classroom && (
                    <option value={classroom.subject.public_id}>
                      {classroom.subject.code} — {classroom.subject.name}
                    </option>
                  )}
                  {subjectOptions.map((subject) => (
                    <option key={subject.public_id} value={subject.public_id}>
                      {subject.code} — {subject.name}
                    </option>
                  ))}
                </NativeSelect>
              )}
            </FormField>
            {subjects.isSuccess && subjectOptions.length === 0 && (
              <p className="text-sm text-muted-foreground">{t("classes.form.noSubjects")}</p>
            )}
            <div className="grid gap-4 sm:grid-cols-2">
              <FormField label={t("classes.fields.code")} error={fieldError(errors.code?.message)}>
                {(control) => <Input {...control} autoComplete="off" {...form.register("code")} />}
              </FormField>
              <FormField
                label={t("classes.fields.academicYear")}
                error={fieldError(errors.academic_year?.message)}
              >
                {(control) => (
                  <Controller
                    control={form.control}
                    name="academic_year"
                    render={({ field }) => (
                      <Input
                        {...control}
                        type="number"
                        inputMode="numeric"
                        min={2000}
                        max={2100}
                        name={field.name}
                        ref={field.ref}
                        onBlur={field.onBlur}
                        value={Number.isNaN(field.value) ? "" : field.value}
                        onChange={(event) => field.onChange(event.target.valueAsNumber)}
                      />
                    )}
                  />
                )}
              </FormField>
            </div>
            <FormField label={t("classes.fields.name")} error={fieldError(errors.name?.message)}>
              {(control) => <Input {...control} autoComplete="off" {...form.register("name")} />}
            </FormField>
            <FormField
              label={t("classes.fields.gradeLevel")}
              error={fieldError(errors.grade_level?.message)}
            >
              {(control) => (
                <Input {...control} autoComplete="off" {...form.register("grade_level")} />
              )}
            </FormField>
            {!classroom && (
              <FormField
                label={t("classes.fields.tutor")}
                description={t("classes.form.tutorHint")}
              >
                {(control) => (
                  <NativeSelect {...control} {...form.register("tutor_membership_id")}>
                    <option value="">{t("classes.form.noTutor")}</option>
                    {tutors.options.map((tutor) => (
                      <option key={tutor.membership_public_id} value={tutor.membership_public_id}>
                        {tutor.name}
                      </option>
                    ))}
                  </NativeSelect>
                )}
              </FormField>
            )}
            <FormField
              label={t("classes.fields.description")}
              error={fieldError(errors.description?.message)}
            >
              {(control) => <Textarea {...control} rows={3} {...form.register("description")} />}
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
              {t("common.save")}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
