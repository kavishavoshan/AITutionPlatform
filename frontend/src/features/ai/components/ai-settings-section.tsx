"use client";

import { useEffect, useId, useState, type FormEvent } from "react";
import { Controller, useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { KeyRound, LoaderCircle } from "lucide-react";
import { toast } from "sonner";

import { ErrorState, LoadingState } from "@/components/common/states";
import { ConfirmDialog } from "@/components/forms/confirm-dialog";
import { FormField } from "@/components/forms/form-field";
import { NativeSelect } from "@/components/forms/native-select";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import {
  useAiSettings,
  useRemoveAiCredential,
  useReplaceAiCredential,
  useUpdateAiSettings,
} from "@/hooks/ai/use-ai-settings";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { aiBudgetFormSchema, aiCredentialFormSchema } from "@/lib/exams/schemas";
import type { TranslationKey } from "@/lib/i18n/messages/en";
import { getTenantAdminErrorMessage } from "@/lib/tenant-admin/error-messages";
import { useLocale } from "@/providers/locale-provider";
import type { AiBudgetFormValues, AiSettings } from "@/types/exams";

const UNITS = ["", "TOKENS", "USD", "LKR"] as const;

/**
 * Owner-only AI configuration (ai_credentials.manage): the tuition
 * business's own Gemini key, model and monthly budget. The key is
 * write-only: it is cleared from component state as soon as it is
 * submitted, never stored in browser storage and never shown again (only
 * its last four characters).
 */
export function AiSettingsSection() {
  const { t } = useLocale();
  const settings = useAiSettings(true);

  let content;

  if (settings.isPending) {
    content = <LoadingState message={t("ai.loading")} />;
  } else if (settings.isError || !settings.data) {
    const message = getLoadErrorMessage(settings.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void settings.refetch()}
      />
    );
  } else {
    content = (
      <div className="space-y-6">
        <Status settings={settings.data} />
        <CredentialForm settings={settings.data} />
        <BudgetForm settings={settings.data} />
      </div>
    );
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle>
          <h2 className="text-lg font-semibold">{t("ai.title")}</h2>
        </CardTitle>
        <CardDescription>{t("ai.description")}</CardDescription>
      </CardHeader>
      <CardContent>{content}</CardContent>
    </Card>
  );
}

function Status({ settings }: { settings: AiSettings }) {
  const { t } = useLocale();
  const period = settings.budget.current_period;

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-2">
        {settings.availability.available ? (
          <Badge>{t("ai.status.available")}</Badge>
        ) : (
          <Badge variant="outline">
            {t(
              `ai.unavailable.${settings.availability.code ?? "AI_NOT_CONFIGURED"}` as TranslationKey,
            )}
          </Badge>
        )}
        {settings.environment_provider === "fake" && (
          <Badge variant="secondary">{t("ai.testProvider")}</Badge>
        )}
      </div>
      {period && (
        <dl className="grid gap-2 text-sm sm:grid-cols-4">
          {(["limit", "consumed", "uncertain", "available"] as const).map((field) => (
            <div key={field}>
              <dt className="text-xs text-muted-foreground">{t(`ai.budget.${field}`)}</dt>
              <dd className="font-medium tabular-nums">
                {period[field]} {period.unit === "TOKENS" ? t("ai.units.TOKENS") : period.unit}
              </dd>
            </div>
          ))}
        </dl>
      )}
      <p className="text-xs text-muted-foreground">{t("ai.budget.estimateNote")}</p>
    </div>
  );
}

function CredentialForm({ settings }: { settings: AiSettings }) {
  const { t } = useLocale();
  const id = useId();
  const [value, setValue] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [confirmRemove, setConfirmRemove] = useState(false);
  const [saveError, setSaveError] = useState<Error | null>(null);
  const replace = useReplaceAiCredential();
  const remove = useRemoveAiCredential();

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const parsed = aiCredentialFormSchema.safeParse({ api_key: value });

    if (!parsed.success) {
      setError(t("ai.validation.key"));
      return;
    }

    // Clear the key from component state before the request completes.
    setValue("");
    setError(null);
    setSaveError(null);
    replace.mutate(parsed.data.api_key, {
      onSuccess: () => toast.success(t("ai.credential.saved")),
      onError: (failure) => setSaveError(failure),
      // The mutation variables hold the key: discard them as soon as the request ends.
      onSettled: () => replace.reset(),
    });
  };

  return (
    <form onSubmit={submit} className="space-y-3" autoComplete="off">
      <div className="flex items-center gap-2 text-sm">
        <KeyRound aria-hidden="true" className="size-4 text-muted-foreground" />
        {settings.credential.configured ? (
          <span>{t("ai.credential.configured", { hint: settings.credential.hint ?? "" })}</span>
        ) : (
          <span>{t("ai.credential.missing")}</span>
        )}
      </div>
      <div className="space-y-2">
        <Label htmlFor={id}>
          {settings.credential.configured ? t("ai.credential.replace") : t("ai.credential.add")}
        </Label>
        <Input
          id={id}
          type="password"
          autoComplete="new-password"
          spellCheck={false}
          value={value}
          onChange={(event) => setValue(event.target.value)}
          aria-invalid={error ? true : undefined}
          aria-describedby={`${id}-hint`}
        />
        <p id={`${id}-hint`} className="text-xs text-muted-foreground">
          {t("ai.credential.hint")}
        </p>
        {error && (
          <p role="alert" className="text-sm text-destructive">
            {error}
          </p>
        )}
      </div>
      <div className="flex flex-wrap justify-end gap-2">
        {settings.credential.configured && (
          <Button type="button" variant="outline" onClick={() => setConfirmRemove(true)}>
            {t("ai.credential.remove")}
          </Button>
        )}
        <Button type="submit" disabled={replace.isPending || value === ""}>
          {replace.isPending && <LoaderCircle aria-hidden="true" className="animate-spin" />}
          {t("ai.credential.save")}
        </Button>
      </div>
      <MutationError error={saveError} />
      <MutationError error={remove.error} />
      <ConfirmDialog
        open={confirmRemove}
        onOpenChange={setConfirmRemove}
        pending={remove.isPending}
        destructive
        title={t("ai.credential.removeTitle")}
        description={t("ai.credential.removeDescription")}
        confirmLabel={t("ai.credential.remove")}
        onConfirm={() =>
          remove.mutate(undefined, {
            onSuccess: () => {
              setConfirmRemove(false);
              toast.success(t("ai.credential.removed"));
            },
            onError: () => setConfirmRemove(false),
          })
        }
      />
    </form>
  );
}

function BudgetForm({ settings }: { settings: AiSettings }) {
  const { t } = useLocale();
  const update = useUpdateAiSettings();
  const form = useForm<AiBudgetFormValues>({
    resolver: zodResolver(aiBudgetFormSchema),
    defaultValues: values(settings),
  });

  useEffect(() => form.reset(values(settings)), [form, settings]);

  const submit = form.handleSubmit((input) =>
    update.mutate(
      {
        lock_version: settings.lock_version,
        enabled: input.enabled,
        model_code: input.model_code === "" ? null : input.model_code,
        budget_unit: input.budget_unit === "" ? null : input.budget_unit,
        monthly_budget_limit: input.monthly_budget_limit === "" ? null : input.monthly_budget_limit,
      },
      {
        onSuccess: () => toast.success(t("ai.saved")),
        onError: (error) => {
          const message = getTenantAdminErrorMessage(error);
          toast.error(t(message.key, message.params));
        },
      },
    ),
  );

  const fieldError = (name: keyof AiBudgetFormValues) => {
    const message = form.formState.errors[name]?.message;
    return message ? t(message as TranslationKey) : undefined;
  };

  return (
    <form onSubmit={(event) => void submit(event)} className="space-y-4" noValidate>
      <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" className="size-4" {...form.register("enabled")} />
        {t("ai.enabled")}
      </label>
      <FormField label={t("ai.model")} error={fieldError("model_code")}>
        {(field) => (
          <NativeSelect {...field} {...form.register("model_code")}>
            <option value="">{t("ai.modelNone")}</option>
            {settings.models.map((model) => (
              <option key={model.code} value={model.code}>
                {model.name}
              </option>
            ))}
          </NativeSelect>
        )}
      </FormField>
      <div className="grid gap-4 sm:grid-cols-2">
        <FormField label={t("ai.budget.unit")} error={fieldError("budget_unit")}>
          {(field) => (
            <Controller
              control={form.control}
              name="budget_unit"
              render={({ field: controlled }) => (
                <NativeSelect {...field} {...controlled}>
                  {UNITS.map((unit) => (
                    <option key={unit} value={unit}>
                      {t(`ai.units.${unit === "" ? "none" : unit}` as TranslationKey)}
                    </option>
                  ))}
                </NativeSelect>
              )}
            />
          )}
        </FormField>
        <FormField
          label={t("ai.budget.monthlyLimit")}
          error={fieldError("monthly_budget_limit")}
          description={t("ai.budget.monthlyHint")}
        >
          {(field) => (
            <Input {...field} inputMode="decimal" {...form.register("monthly_budget_limit")} />
          )}
        </FormField>
      </div>
      <div className="flex justify-end">
        <Button type="submit" disabled={update.isPending}>
          {update.isPending && <LoaderCircle aria-hidden="true" className="animate-spin" />}
          {t("ai.save")}
        </Button>
      </div>
      {!settings.credential.configured && (
        <Alert>
          <AlertDescription>{t("ai.needsKey")}</AlertDescription>
        </Alert>
      )}
    </form>
  );
}

function values(settings: AiSettings): AiBudgetFormValues {
  const unit = settings.budget.unit;
  return {
    enabled: settings.enabled,
    model_code: settings.model_code ?? "",
    budget_unit: unit === "TOKENS" || unit === "USD" || unit === "LKR" ? unit : "",
    monthly_budget_limit: settings.budget.monthly_limit ?? "",
  };
}
