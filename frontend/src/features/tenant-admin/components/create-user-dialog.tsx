"use client";

import { useEffect, useState } from "react";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { Check, Copy, KeyRound, LoaderCircle, UserPlus } from "lucide-react";

import { FormField } from "@/components/forms/form-field";
import { NativeSelect } from "@/components/forms/native-select";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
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
import { useCreateTenantUser } from "@/hooks/tenant-admin/use-tenant-users";
import { createUserFormSchema } from "@/lib/tenant-admin/schemas";
import { useLocale } from "@/providers/locale-provider";
import type {
  CreateUserFormValues,
  CreateUserInput,
  CreatedTenantUser,
} from "@/types/tenant-admin";

const EMPTY: CreateUserFormValues = {
  name: "",
  email: "",
  role: "tutor",
  contact_phone: "",
  bio: "",
};

function TemporaryPasswordPanel({ created }: { created: CreatedTenantUser }) {
  const { t } = useLocale();
  const [copied, setCopied] = useState(false);

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(created.temporary_password);
      setCopied(true);
    } catch {
      setCopied(false);
    }
  };

  return (
    <div className="space-y-4">
      <Alert>
        <KeyRound aria-hidden="true" />
        <AlertTitle>{t("tenantUsers.create.successTitle", { name: created.user.name })}</AlertTitle>
        <AlertDescription>{t("tenantUsers.create.temporaryPasswordNotice")}</AlertDescription>
      </Alert>
      <div className="space-y-1">
        <p className="text-sm font-medium">{t("tenantUsers.create.temporaryPassword")}</p>
        <div className="flex items-center gap-2">
          <code
            data-testid="temporary-password"
            className="flex-1 rounded-md border bg-muted px-3 py-2 font-mono text-sm break-all select-all"
          >
            {created.temporary_password}
          </code>
          <Button
            type="button"
            variant="outline"
            size="icon"
            onClick={copy}
            aria-label={t("tenantUsers.create.copy")}
          >
            {copied ? <Check aria-hidden="true" /> : <Copy aria-hidden="true" />}
          </Button>
        </div>
        <p aria-live="polite" className="text-xs text-muted-foreground">
          {copied ? t("tenantUsers.create.copied") : t("tenantUsers.create.shownOnce")}
        </p>
      </div>
    </div>
  );
}

export function CreateUserDialog() {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const [open, setOpen] = useState(false);
  const [created, setCreated] = useState<CreatedTenantUser | null>(null);
  const mutation = useCreateTenantUser();

  const { reset: resetMutation } = mutation;

  // Navigating away with the dialog open must not keep the password around.
  useEffect(() => () => resetMutation(), [resetMutation]);

  const form = useForm<CreateUserFormValues, unknown, CreateUserInput>({
    resolver: zodResolver(createUserFormSchema),
    defaultValues: EMPTY,
  });
  const errors = form.formState.errors;

  const close = () => {
    setOpen(false);
    // The temporary password is discarded from memory when the dialog closes.
    setCreated(null);
    form.reset(EMPTY);
    mutation.reset();
  };

  return (
    <>
      <Button type="button" onClick={() => setOpen(true)}>
        <UserPlus aria-hidden="true" />
        {t("tenantUsers.create.open")}
      </Button>
      <Dialog
        open={open}
        onOpenChange={(next) => {
          if (!next && !mutation.isPending) close();
        }}
      >
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{t("tenantUsers.create.title")}</DialogTitle>
            <DialogDescription>{t("tenantUsers.create.description")}</DialogDescription>
          </DialogHeader>

          {created ? (
            <>
              <TemporaryPasswordPanel created={created} />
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
                // Errors are shown by MutationError.
                mutation.mutate(values, { onSuccess: setCreated }),
              )}
            >
              <fieldset disabled={mutation.isPending} className="space-y-4">
                <FormField
                  label={t("tenantUsers.fields.name")}
                  error={fieldError(errors.name?.message)}
                >
                  {(control) => (
                    <Input {...control} autoComplete="off" {...form.register("name")} />
                  )}
                </FormField>
                <FormField
                  label={t("tenantUsers.fields.email")}
                  error={fieldError(errors.email?.message)}
                >
                  {(control) => (
                    <Input
                      {...control}
                      type="email"
                      autoComplete="off"
                      {...form.register("email")}
                    />
                  )}
                </FormField>
                <FormField
                  label={t("tenantUsers.fields.role")}
                  description={t("tenantUsers.create.studentNotice")}
                >
                  {(control) => (
                    <NativeSelect {...control} {...form.register("role")}>
                      <option value="tutor">{t("tenantUsers.roles.tutor")}</option>
                      <option value="tenant_owner">{t("tenantUsers.roles.tenant_owner")}</option>
                    </NativeSelect>
                  )}
                </FormField>
                <FormField
                  label={t("tenantUsers.fields.contactPhone")}
                  error={fieldError(errors.contact_phone?.message)}
                >
                  {(control) => (
                    <Input {...control} type="tel" {...form.register("contact_phone")} />
                  )}
                </FormField>
                <FormField
                  label={t("tenantUsers.fields.bio")}
                  error={fieldError(errors.bio?.message)}
                >
                  {(control) => <Textarea {...control} rows={3} {...form.register("bio")} />}
                </FormField>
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
                  {t("tenantUsers.create.submit")}
                </Button>
              </DialogFooter>
            </form>
          )}
        </DialogContent>
      </Dialog>
    </>
  );
}
