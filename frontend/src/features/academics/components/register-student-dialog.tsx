"use client";

import { useEffect, useState } from "react";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { LoaderCircle, UserPlus } from "lucide-react";

import { FormField } from "@/components/forms/form-field";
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
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { TemporaryPasswordPanel } from "@/features/tenant-admin/components/temporary-password-panel";
import { useFieldError } from "@/features/tenant-admin/components/use-field-error";
import { useRegisterStudent } from "@/hooks/academics/use-academics";
import { registerStudentFormSchema } from "@/lib/academics/schemas";
import { useLocale } from "@/providers/locale-provider";
import type {
  RegisterStudentFormValues,
  RegisterStudentInput,
  StudentCredentials,
} from "@/types/academics";

const EMPTY: RegisterStudentFormValues = {
  name: "",
  email: "",
  student_code: "",
  contact_phone: "",
  guardian_contact: "",
  academic_level: "",
  admitted_on: "",
};

/**
 * Registers one student. The one-time temporary password is held only in
 * this component's state and discarded when the dialog closes or unmounts.
 */
export function RegisterStudentDialog() {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const [open, setOpen] = useState(false);
  const [created, setCreated] = useState<StudentCredentials | null>(null);
  const mutation = useRegisterStudent();
  const { reset: resetMutation } = mutation;

  useEffect(() => () => resetMutation(), [resetMutation]);

  const form = useForm<RegisterStudentFormValues, unknown, RegisterStudentInput>({
    resolver: zodResolver(registerStudentFormSchema),
    defaultValues: EMPTY,
  });
  const errors = form.formState.errors;

  const close = () => {
    setOpen(false);
    setCreated(null);
    form.reset(EMPTY);
    mutation.reset();
  };

  const text = (
    name: keyof RegisterStudentFormValues,
    label: string,
    options: { type?: string; description?: string; autoComplete?: string } = {},
  ) => (
    <FormField
      label={label}
      description={options.description}
      error={fieldError(errors[name]?.message)}
    >
      {(control) => (
        <Input
          {...control}
          type={options.type ?? "text"}
          autoComplete={options.autoComplete ?? "off"}
          {...form.register(name)}
        />
      )}
    </FormField>
  );

  return (
    <>
      <Button type="button" onClick={() => setOpen(true)}>
        <UserPlus aria-hidden="true" />
        {t("students.register.open")}
      </Button>
      <Dialog
        open={open}
        onOpenChange={(next) => {
          if (!next && !mutation.isPending) close();
        }}
      >
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{t("students.register.title")}</DialogTitle>
            <DialogDescription>{t("students.register.description")}</DialogDescription>
          </DialogHeader>

          {created ? (
            <>
              <TemporaryPasswordPanel
                title={t("students.register.successTitle", {
                  name: created.student.name,
                  code: created.student.student_code,
                })}
                password={created.temporary_password}
              />
              <DialogFooter>
                <Button type="button" onClick={close}>
                  {t("tenantUsers.create.done")}
                </Button>
              </DialogFooter>
            </>
          ) : (
            <form
              noValidate
              className="space-y-4"
              onSubmit={form.handleSubmit((values) =>
                mutation.mutate(values, { onSuccess: setCreated }),
              )}
            >
              <fieldset disabled={mutation.isPending} className="space-y-4">
                {text("name", t("students.fields.name"))}
                {text("email", t("students.fields.email"), {
                  type: "email",
                  description: t("students.register.emailNotice"),
                })}
                {text("student_code", t("students.fields.code"), {
                  description: t("students.register.codeHint"),
                })}
                <div className="grid gap-4 sm:grid-cols-2">
                  {text("academic_level", t("students.fields.academicLevel"))}
                  {text("admitted_on", t("students.fields.admittedOn"), { type: "date" })}
                </div>
                {text("contact_phone", t("students.fields.contactPhone"), { type: "tel" })}
                {text("guardian_contact", t("students.fields.guardianContact"), {
                  description: t("students.register.privacyNotice"),
                })}
              </fieldset>
              <MutationError error={mutation.error} />
              <DialogFooter>
                <Button
                  type="button"
                  variant="outline"
                  disabled={mutation.isPending}
                  onClick={close}
                >
                  {t("common.cancel")}
                </Button>
                <Button type="submit" disabled={mutation.isPending}>
                  {mutation.isPending && (
                    <LoaderCircle
                      aria-hidden="true"
                      className="animate-spin motion-reduce:animate-none"
                    />
                  )}
                  {t("students.register.submit")}
                </Button>
              </DialogFooter>
            </form>
          )}
        </DialogContent>
      </Dialog>
    </>
  );
}
