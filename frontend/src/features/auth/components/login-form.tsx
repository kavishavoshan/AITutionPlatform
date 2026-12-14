"use client";

import { useId, useState } from "react";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { CircleAlert, Eye, EyeOff, LoaderCircle } from "lucide-react";

import { toast } from "sonner";

import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { API_ERROR_CODES } from "@/constants/api-errors";
import { ApiError } from "@/lib/api/api-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { useLogin } from "@/hooks/auth/use-login";
import { getLoginErrorMessage } from "@/lib/auth/error-messages";
import { loginFormSchema } from "@/lib/auth/schemas";
import { isTranslationKey } from "@/lib/i18n/translate";
import { useLocale } from "@/providers/locale-provider";
import type { LoginCredentials, LoginFormValues } from "@/types/auth";

export function LoginForm() {
  const { t } = useLocale();
  const login = useLogin();
  const [showPassword, setShowPassword] = useState(false);
  const ids = {
    email: useId(),
    emailError: useId(),
    password: useId(),
    passwordError: useId(),
  };

  const form = useForm<LoginFormValues, unknown, LoginCredentials>({
    resolver: zodResolver(loginFormSchema),
    defaultValues: { email: "", password: "" },
    mode: "onSubmit",
  });

  const { errors } = form.formState;
  const isSubmitting = login.isPending;

  const fieldError = (message: string | undefined) =>
    message ? (isTranslationKey(message) ? t(message) : message) : null;

  const emailError = fieldError(errors.email?.message);
  const passwordError = fieldError(errors.password?.message);
  const submitError = login.isError ? getLoginErrorMessage(login.error) : null;

  const onSubmit = form.handleSubmit(async (values) => {
    if (login.isPending) {
      return;
    }

    try {
      await login.mutateAsync(values);
    } catch (error) {
      // Credentials are never kept after a failed attempt.
      form.resetField("password");

      // The page redirects once the existing session is confirmed; say why.
      if (error instanceof ApiError && error.code === API_ERROR_CODES.ALREADY_AUTHENTICATED) {
        toast.info(t("auth.login.errors.alreadyAuthenticated"));
      }
    }
  });

  return (
    <form noValidate onSubmit={onSubmit} className="space-y-5" aria-busy={isSubmitting}>
      {submitError && (
        <Alert variant="destructive">
          <CircleAlert aria-hidden="true" />
          <AlertTitle>{t("auth.login.errors.title")}</AlertTitle>
          <AlertDescription>
            <p>{t(submitError.key, submitError.params)}</p>
            {submitError.requestId && (
              <p className="font-mono text-xs break-all">
                {t("common.requestId")}: {submitError.requestId}
              </p>
            )}
          </AlertDescription>
        </Alert>
      )}

      <div className="space-y-2">
        <Label htmlFor={ids.email}>{t("auth.login.email")}</Label>
        <Input
          id={ids.email}
          type="email"
          inputMode="email"
          autoComplete="username"
          autoCapitalize="none"
          spellCheck={false}
          placeholder={t("auth.login.emailPlaceholder")}
          className="h-10"
          disabled={isSubmitting}
          aria-invalid={emailError ? true : undefined}
          aria-describedby={emailError ? ids.emailError : undefined}
          {...form.register("email")}
        />
        {emailError && (
          <p id={ids.emailError} className="text-sm text-destructive">
            {emailError}
          </p>
        )}
      </div>

      <div className="space-y-2">
        <Label htmlFor={ids.password}>{t("auth.login.password")}</Label>
        <div className="relative">
          <Input
            id={ids.password}
            type={showPassword ? "text" : "password"}
            autoComplete="current-password"
            className="h-10 pr-11"
            disabled={isSubmitting}
            aria-invalid={passwordError ? true : undefined}
            aria-describedby={passwordError ? ids.passwordError : undefined}
            {...form.register("password")}
          />
          <Button
            type="button"
            variant="ghost"
            size="icon"
            className="absolute top-1 right-1"
            aria-controls={ids.password}
            aria-pressed={showPassword}
            aria-label={showPassword ? t("auth.login.hidePassword") : t("auth.login.showPassword")}
            onClick={() => setShowPassword((value) => !value)}
          >
            {showPassword ? <EyeOff aria-hidden="true" /> : <Eye aria-hidden="true" />}
          </Button>
        </div>
        {passwordError && (
          <p id={ids.passwordError} className="text-sm text-destructive">
            {passwordError}
          </p>
        )}
      </div>

      <Button type="submit" size="lg" className="h-10 w-full" disabled={isSubmitting}>
        {isSubmitting && (
          <LoaderCircle aria-hidden="true" className="animate-spin motion-reduce:animate-none" />
        )}
        {isSubmitting ? t("auth.login.submitting") : t("auth.login.submit")}
      </Button>
    </form>
  );
}
