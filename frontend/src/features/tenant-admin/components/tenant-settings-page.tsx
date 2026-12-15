"use client";

import { useEffect, useMemo, type ReactNode } from "react";
import { Controller, useForm, useWatch } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { Info, LoaderCircle, Lock } from "lucide-react";
import { toast } from "sonner";

import { ErrorState, LoadingState } from "@/components/common/states";
import { FormField } from "@/components/forms/form-field";
import { NativeSelect } from "@/components/forms/native-select";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { AiSettingsSection } from "@/features/ai/components/ai-settings-section";
import { useTenantPermission } from "@/features/auth/components/active-tenant-provider";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { useFieldError } from "@/features/tenant-admin/components/use-field-error";
import {
  useTenantSettings,
  useUpdateTenantSettings,
} from "@/hooks/tenant-admin/use-tenant-settings";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { LOCALE_LABELS } from "@/lib/i18n/locales";
import {
  SUPPORTED_UPLOAD_MIME_TYPES,
  brandingFormSchema,
  createUploadFormSchema,
  preferencesFormSchema,
  profileFormSchema,
  publicationFormSchema,
  type TenantSettingsUpdate,
  type UploadMimeType,
} from "@/lib/tenant-admin/schemas";
import type { TranslationKey } from "@/lib/i18n/messages/en";
import { useLocale } from "@/providers/locale-provider";
import type { TenantSettings } from "@/types/tenant-admin";

const MIME_LABELS: Record<UploadMimeType, string> = {
  "application/pdf": "PDF",
  "image/jpeg": "JPEG",
  "image/png": "PNG",
  "image/webp": "WebP",
};

function timezoneOptions(current: string): string[] {
  let zones: string[] = [];

  try {
    zones = Intl.supportedValuesOf("timeZone");
  } catch {
    zones = ["Asia/Colombo", "UTC"];
  }

  return zones.includes(current) ? zones : [current, ...zones];
}

interface SectionProps {
  settings: TenantSettings;
  canManage: boolean;
}

function useSaveSection() {
  const { t } = useLocale();
  const mutation = useUpdateTenantSettings();

  const save = (update: TenantSettingsUpdate) =>
    mutation.mutate(update, { onSuccess: () => toast.success(t("tenantSettings.saved")) });

  return { save, mutation };
}

function SectionCard({
  title,
  description,
  children,
}: {
  title: string;
  description: string;
  children: ReactNode;
}) {
  return (
    <Card>
      <CardHeader>
        <CardTitle>
          <h2 className="text-lg font-semibold">{title}</h2>
        </CardTitle>
        <CardDescription>{description}</CardDescription>
      </CardHeader>
      <CardContent>{children}</CardContent>
    </Card>
  );
}

function SaveButton({ pending, label }: { pending: boolean; label: string }) {
  const { t } = useLocale();

  return (
    <div className="flex justify-end">
      <Button type="submit" disabled={pending}>
        {pending && (
          <LoaderCircle aria-hidden="true" className="animate-spin motion-reduce:animate-none" />
        )}
        {pending ? t("tenantSettings.saving") : label}
      </Button>
    </div>
  );
}

/* ---------------------------------------------------------------- */

function ProfileSection({ settings, canManage }: SectionProps) {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const { save, mutation } = useSaveSection();

  const values = useMemo(
    () => ({
      name: settings.profile.name,
      description: settings.profile.description ?? "",
      contact_email: settings.profile.contact_email ?? "",
      contact_phone: settings.profile.contact_phone ?? "",
    }),
    [settings.profile],
  );

  const form = useForm({ resolver: zodResolver(profileFormSchema), values });
  const errors = form.formState.errors;

  return (
    <SectionCard
      title={t("tenantSettings.profile.title")}
      description={t("tenantSettings.profile.description")}
    >
      <form
        noValidate
        className="space-y-4"
        onSubmit={form.handleSubmit((data) =>
          save({
            profile: {
              name: data.name,
              description: data.description || null,
              contact_email: data.contact_email || null,
              contact_phone: data.contact_phone || null,
            },
          }),
        )}
      >
        <fieldset disabled={!canManage || mutation.isPending} className="space-y-4">
          <FormField
            label={t("tenantSettings.profile.name")}
            error={fieldError(errors.name?.message)}
          >
            {(control) => (
              <Input {...control} autoComplete="organization" {...form.register("name")} />
            )}
          </FormField>
          <FormField
            label={t("tenantSettings.profile.businessDescription")}
            error={fieldError(errors.description?.message)}
          >
            {(control) => <Textarea {...control} rows={3} {...form.register("description")} />}
          </FormField>
          <div className="grid gap-4 sm:grid-cols-2">
            <FormField
              label={t("tenantSettings.profile.contactEmail")}
              error={fieldError(errors.contact_email?.message)}
            >
              {(control) => (
                <Input
                  {...control}
                  type="email"
                  autoComplete="email"
                  {...form.register("contact_email")}
                />
              )}
            </FormField>
            <FormField
              label={t("tenantSettings.profile.contactPhone")}
              error={fieldError(errors.contact_phone?.message)}
            >
              {(control) => (
                <Input
                  {...control}
                  type="tel"
                  autoComplete="tel"
                  {...form.register("contact_phone")}
                />
              )}
            </FormField>
          </div>
        </fieldset>
        <MutationError error={mutation.error} />
        {canManage && <SaveButton pending={mutation.isPending} label={t("tenantSettings.save")} />}
      </form>
    </SectionCard>
  );
}

function BrandingSection({ settings, canManage }: SectionProps) {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const { save, mutation } = useSaveSection();

  const values = useMemo(
    () => ({
      primary_color: settings.branding.primary_color ?? "",
      tagline: settings.branding.tagline ?? "",
    }),
    [settings.branding],
  );

  const form = useForm({ resolver: zodResolver(brandingFormSchema), values });
  const errors = form.formState.errors;
  const color = useWatch({ control: form.control, name: "primary_color" });
  const tagline = useWatch({ control: form.control, name: "tagline" });
  const previewColor = /^#[0-9a-fA-F]{6}$/.test(color) ? color : "#2563eb";

  return (
    <SectionCard
      title={t("tenantSettings.branding.title")}
      description={t("tenantSettings.branding.description")}
    >
      <form
        noValidate
        className="space-y-4"
        onSubmit={form.handleSubmit((data) =>
          save({
            branding: {
              primary_color: data.primary_color ? data.primary_color.toLowerCase() : null,
              tagline: data.tagline || null,
            },
          }),
        )}
      >
        <fieldset disabled={!canManage || mutation.isPending} className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-2">
            <FormField
              label={t("tenantSettings.branding.primaryColor")}
              description={t("tenantSettings.branding.primaryColorHint")}
              error={fieldError(errors.primary_color?.message)}
            >
              {(control) => (
                <div className="flex items-center gap-2">
                  <input
                    type="color"
                    aria-hidden="true"
                    tabIndex={-1}
                    className="h-9 w-12 shrink-0 cursor-pointer rounded-md border bg-transparent"
                    value={previewColor}
                    onChange={(event) =>
                      form.setValue("primary_color", event.target.value, { shouldDirty: true })
                    }
                  />
                  <Input {...control} placeholder="#2563eb" {...form.register("primary_color")} />
                </div>
              )}
            </FormField>
            <FormField
              label={t("tenantSettings.branding.tagline")}
              error={fieldError(errors.tagline?.message)}
            >
              {(control) => <Input {...control} {...form.register("tagline")} />}
            </FormField>
          </div>
          <div aria-hidden="true" className="flex items-center gap-3 rounded-lg border p-3 text-sm">
            <span
              className="size-8 shrink-0 rounded-md"
              style={{ backgroundColor: previewColor }}
            />
            <span className="font-medium">{settings.profile.name}</span>
            <span className="truncate text-muted-foreground">{tagline}</span>
          </div>
          <p className="text-xs text-muted-foreground">
            {t("tenantSettings.branding.logoDeferred")}
          </p>
        </fieldset>
        <MutationError error={mutation.error} />
        {canManage && <SaveButton pending={mutation.isPending} label={t("tenantSettings.save")} />}
      </form>
    </SectionCard>
  );
}

function PreferencesSection({ settings, canManage }: SectionProps) {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const { save, mutation } = useSaveSection();
  const zones = useMemo(
    () => timezoneOptions(settings.preferences.timezone),
    [settings.preferences.timezone],
  );

  const form = useForm({
    resolver: zodResolver(preferencesFormSchema),
    values: settings.preferences,
  });

  return (
    <SectionCard
      title={t("tenantSettings.preferences.title")}
      description={t("tenantSettings.preferences.description")}
    >
      <form
        noValidate
        className="space-y-4"
        onSubmit={form.handleSubmit((data) => save({ preferences: data }))}
      >
        <fieldset disabled={!canManage || mutation.isPending} className="grid gap-4 sm:grid-cols-2">
          <FormField
            label={t("tenantSettings.preferences.locale")}
            error={fieldError(form.formState.errors.locale?.message)}
          >
            {(control) => (
              <NativeSelect {...control} {...form.register("locale")}>
                <option value="en">{LOCALE_LABELS.en}</option>
                <option value="si">{LOCALE_LABELS.si}</option>
              </NativeSelect>
            )}
          </FormField>
          <FormField
            label={t("tenantSettings.preferences.timezone")}
            error={fieldError(form.formState.errors.timezone?.message)}
          >
            {(control) => (
              <NativeSelect {...control} {...form.register("timezone")}>
                {zones.map((zone) => (
                  <option key={zone} value={zone}>
                    {zone}
                  </option>
                ))}
              </NativeSelect>
            )}
          </FormField>
        </fieldset>
        <MutationError error={mutation.error} />
        {canManage && <SaveButton pending={mutation.isPending} label={t("tenantSettings.save")} />}
      </form>
    </SectionCard>
  );
}

function PublicationSection({ settings, canManage }: SectionProps) {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const { save, mutation } = useSaveSection();

  const form = useForm({
    resolver: zodResolver(publicationFormSchema),
    values: settings.publication,
  });

  const mode = useWatch({ control: form.control, name: "mode" });

  useEffect(() => {
    if (mode === "manual") {
      form.setValue("automatic_enabled", false);
    }
  }, [form, mode]);

  return (
    <SectionCard
      title={t("tenantSettings.publication.title")}
      description={t("tenantSettings.publication.description")}
    >
      <form
        noValidate
        className="space-y-4"
        onSubmit={form.handleSubmit((data) => save({ publication: data }))}
      >
        <fieldset disabled={!canManage || mutation.isPending} className="space-y-4">
          <FormField label={t("tenantSettings.publication.mode")}>
            {(control) => (
              <NativeSelect {...control} {...form.register("mode")}>
                <option value="manual">{t("tenantSettings.publication.modeManual")}</option>
                <option value="automatic">{t("tenantSettings.publication.modeAutomatic")}</option>
              </NativeSelect>
            )}
          </FormField>
          <Controller
            control={form.control}
            name="automatic_enabled"
            render={({ field, fieldState }) => (
              <div className="space-y-1">
                <label className="flex items-start gap-2 text-sm">
                  <input
                    type="checkbox"
                    className="mt-0.5 size-4 accent-primary"
                    checked={field.value}
                    disabled={mode !== "automatic"}
                    onChange={(event) => field.onChange(event.target.checked)}
                    onBlur={field.onBlur}
                  />
                  <span>{t("tenantSettings.publication.automaticEnabled")}</span>
                </label>
                {fieldState.error && (
                  <p className="text-sm text-destructive">{fieldError(fieldState.error.message)}</p>
                )}
              </div>
            )}
          />
          <Alert>
            <Info aria-hidden="true" />
            <AlertDescription>{t("tenantSettings.publication.safeguardNotice")}</AlertDescription>
          </Alert>
        </fieldset>
        <MutationError error={mutation.error} />
        {canManage && <SaveButton pending={mutation.isPending} label={t("tenantSettings.save")} />}
      </form>
    </SectionCard>
  );
}

function UploadSection({ settings, canManage }: SectionProps) {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const { save, mutation } = useSaveSection();
  const limits = settings.platform_limits;
  const schema = useMemo(() => createUploadFormSchema(limits), [limits]);

  const form = useForm({ resolver: zodResolver(schema), values: settings.upload_limits });
  const errors = form.formState.errors;

  return (
    <SectionCard
      title={t("tenantSettings.uploads.title")}
      description={t("tenantSettings.uploads.description")}
    >
      <form
        noValidate
        className="space-y-4"
        onSubmit={form.handleSubmit((data) => save({ upload_limits: data }))}
      >
        <fieldset disabled={!canManage || mutation.isPending} className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-2">
            <FormField
              label={t("tenantSettings.uploads.maxFileSize")}
              description={t("tenantSettings.uploads.platformMaximum", {
                value: limits.max_file_size_mb,
              })}
              error={fieldError(errors.max_file_size_mb?.message)}
            >
              {(control) => (
                <Input
                  {...control}
                  type="number"
                  inputMode="numeric"
                  min={1}
                  max={limits.max_file_size_mb}
                  {...form.register("max_file_size_mb", { valueAsNumber: true })}
                />
              )}
            </FormField>
            <FormField
              label={t("tenantSettings.uploads.maxPages")}
              description={t("tenantSettings.uploads.platformMaximum", { value: limits.max_pages })}
              error={fieldError(errors.max_pages?.message)}
            >
              {(control) => (
                <Input
                  {...control}
                  type="number"
                  inputMode="numeric"
                  min={1}
                  max={limits.max_pages}
                  {...form.register("max_pages", { valueAsNumber: true })}
                />
              )}
            </FormField>
          </div>
          <Controller
            control={form.control}
            name="allowed_mime_types"
            render={({ field, fieldState }) => (
              <fieldset className="space-y-2">
                <legend className="text-sm font-medium">
                  {t("tenantSettings.uploads.allowedTypes")}
                </legend>
                <div className="flex flex-wrap gap-4">
                  {SUPPORTED_UPLOAD_MIME_TYPES.filter((type) =>
                    limits.allowed_mime_types.includes(type),
                  ).map((type) => (
                    <label key={type} className="flex items-center gap-2 text-sm">
                      <input
                        type="checkbox"
                        className="size-4 accent-primary"
                        checked={field.value.includes(type)}
                        onChange={(event) =>
                          field.onChange(
                            event.target.checked
                              ? SUPPORTED_UPLOAD_MIME_TYPES.filter(
                                  (candidate) =>
                                    candidate === type || field.value.includes(candidate),
                                )
                              : field.value.filter((candidate) => candidate !== type),
                          )
                        }
                      />
                      {MIME_LABELS[type]}
                    </label>
                  ))}
                </div>
                {fieldState.error && (
                  <p className="text-sm text-destructive">{fieldError(fieldState.error.message)}</p>
                )}
              </fieldset>
            )}
          />
        </fieldset>
        <MutationError error={mutation.error} />
        {canManage && <SaveButton pending={mutation.isPending} label={t("tenantSettings.save")} />}
      </form>
    </SectionCard>
  );
}

const STATUS_LABELS: Record<TenantSettings["tenant"]["status"], TranslationKey> = {
  active: "tenantSettings.status.active",
  suspended: "tenantSettings.status.suspended",
  closed: "tenantSettings.status.closed",
};

function PlatformInfoSection({ settings }: { settings: TenantSettings }) {
  const { t, locale } = useLocale();
  const formatDate = (value: string | null) =>
    value
      ? new Intl.DateTimeFormat(locale === "si" ? "si-LK" : "en-GB", {
          dateStyle: "medium",
        }).format(new Date(value))
      : "—";

  return (
    <SectionCard
      title={t("tenantSettings.platform.title")}
      description={t("tenantSettings.platform.description")}
    >
      <dl className="grid gap-4 text-sm sm:grid-cols-3">
        <div>
          <dt className="text-muted-foreground">{t("tenantSettings.platform.slug")}</dt>
          <dd className="font-mono">{settings.tenant.slug}</dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("tenantSettings.platform.status")}</dt>
          <dd>
            <Badge variant="secondary">{t(STATUS_LABELS[settings.tenant.status])}</Badge>
          </dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("tenantSettings.platform.activatedAt")}</dt>
          <dd>{formatDate(settings.tenant.activated_at)}</dd>
        </div>
      </dl>
    </SectionCard>
  );
}

export function TenantSettingsPage() {
  const { t } = useLocale();
  const canManage = useTenantPermission("tenant.settings.manage");
  const canManageAi = useTenantPermission("ai_credentials.manage");
  const settings = useTenantSettings();

  let content: ReactNode;

  if (settings.isPending) {
    content = <LoadingState message={t("tenantSettings.loading")} />;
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
        {!canManage && (
          <Alert>
            <Lock aria-hidden="true" />
            <AlertDescription>{t("tenantSettings.viewOnly")}</AlertDescription>
          </Alert>
        )}
        <ProfileSection settings={settings.data} canManage={canManage} />
        <BrandingSection settings={settings.data} canManage={canManage} />
        <PreferencesSection settings={settings.data} canManage={canManage} />
        <PublicationSection settings={settings.data} canManage={canManage} />
        <UploadSection settings={settings.data} canManage={canManage} />
        {canManageAi && <AiSettingsSection />}
        <PlatformInfoSection settings={settings.data} />
      </div>
    );
  }

  return (
    <PageContainer className="max-w-4xl">
      <PageHeader title={t("tenantSettings.title")} description={t("tenantSettings.subtitle")} />
      {content}
    </PageContainer>
  );
}
