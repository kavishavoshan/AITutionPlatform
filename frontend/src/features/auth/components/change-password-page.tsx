"use client";

import { useState } from "react";
import { useSearchParams } from "next/navigation";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { KeyRound, LoaderCircle } from "lucide-react";
import { toast } from "sonner";

import { LanguageSwitcher } from "@/components/common/language-switcher";
import { ThemeToggle } from "@/components/common/theme-toggle";
import { FormField } from "@/components/forms/form-field";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { SignOutButton } from "@/features/auth/components/user-menu";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { useFieldError } from "@/features/tenant-admin/components/use-field-error";
import { useChangePassword } from "@/hooks/auth/use-change-password";
import { useRedirect } from "@/hooks/auth/use-redirect";
import { useSession } from "@/hooks/auth/use-session";
import { ApiError } from "@/lib/api/api-error";
import { RETURN_TO_PARAM, sanitizeReturnTo } from "@/lib/auth/redirects";
import { resolvePostLoginDestination } from "@/lib/auth/workspaces";
import { changePasswordFormSchema } from "@/lib/tenant-admin/schemas";
import { useLocale } from "@/providers/locale-provider";
import type { ChangePasswordFormValues, ChangePasswordInput } from "@/types/tenant-admin";

export function ChangePasswordPage() {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const { user } = useSession();
  const searchParams = useSearchParams();
  const mutation = useChangePassword();
  const [done, setDone] = useState(false);
  const returnTo = sanitizeReturnTo(searchParams.get(RETURN_TO_PARAM));
  const forced = user?.must_change_password === true;

  const form = useForm<ChangePasswordFormValues, unknown, ChangePasswordInput>({
    resolver: zodResolver(changePasswordFormSchema),
    defaultValues: { current_password: "", password: "", password_confirmation: "" },
  });
  const errors = form.formState.errors;

  // After a successful change, continue once the refreshed session no longer
  // requires a password change.
  useRedirect(
    done && user && !user.must_change_password ? resolvePostLoginDestination(user, returnTo) : null,
  );

  return (
    <div className="flex min-h-screen flex-col">
      <header className="flex items-center justify-end gap-1 p-[var(--app-page-padding)]">
        <LanguageSwitcher />
        <ThemeToggle />
      </header>
      <main
        id="main-content"
        className="flex flex-1 items-start justify-center p-[var(--app-page-padding)] pt-0 sm:items-center"
      >
        <Card className="w-full max-w-md">
          <CardHeader className="space-y-1">
            <CardTitle>
              <h1 className="flex items-center gap-2 text-2xl font-semibold tracking-tight">
                <KeyRound aria-hidden="true" className="size-6 text-primary" />
                {t("password.title")}
              </h1>
            </CardTitle>
            <CardDescription>
              {forced ? t("password.forcedDescription") : t("password.description")}
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-5">
            {forced && (
              <Alert>
                <KeyRound aria-hidden="true" />
                <AlertDescription>{t("password.forcedNotice")}</AlertDescription>
              </Alert>
            )}
            <form
              noValidate
              className="space-y-4"
              onSubmit={form.handleSubmit(async (input) => {
                try {
                  await mutation.mutateAsync(input);
                  toast.success(t("password.changed"));
                  setDone(true);
                } catch (error) {
                  form.resetField("current_password");
                  if (error instanceof ApiError && error.fields?.current_password) {
                    form.setError("current_password", {
                      message: "password.validation.currentIncorrect",
                    });
                  }
                }
              })}
            >
              <fieldset disabled={mutation.isPending || done} className="space-y-4">
                <FormField
                  label={t("password.current")}
                  error={fieldError(errors.current_password?.message)}
                >
                  {(control) => (
                    <Input
                      {...control}
                      type="password"
                      autoComplete="current-password"
                      {...form.register("current_password")}
                    />
                  )}
                </FormField>
                <FormField
                  label={t("password.new")}
                  description={t("password.policyHint")}
                  error={fieldError(errors.password?.message)}
                >
                  {(control) => (
                    <Input
                      {...control}
                      type="password"
                      autoComplete="new-password"
                      {...form.register("password")}
                    />
                  )}
                </FormField>
                <FormField
                  label={t("password.confirm")}
                  error={fieldError(errors.password_confirmation?.message)}
                >
                  {(control) => (
                    <Input
                      {...control}
                      type="password"
                      autoComplete="new-password"
                      {...form.register("password_confirmation")}
                    />
                  )}
                </FormField>
              </fieldset>
              {!(mutation.error instanceof ApiError && mutation.error.fields?.current_password) && (
                <MutationError error={mutation.error} />
              )}
              <Button type="submit" className="h-10 w-full" disabled={mutation.isPending || done}>
                {mutation.isPending && (
                  <LoaderCircle
                    aria-hidden="true"
                    className="animate-spin motion-reduce:animate-none"
                  />
                )}
                {t("password.submit")}
              </Button>
            </form>
            {forced && (
              <div className="flex justify-center">
                <SignOutButton />
              </div>
            )}
          </CardContent>
        </Card>
      </main>
    </div>
  );
}
