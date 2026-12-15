"use client";

import Link from "next/link";
import { useMemo, useState, type ReactNode } from "react";
import { useParams } from "next/navigation";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { ArrowLeft, LoaderCircle, ShieldCheck, UserCheck, UserX } from "lucide-react";
import { toast } from "sonner";

import { ErrorState, LoadingState } from "@/components/common/states";
import { ConfirmDialog } from "@/components/forms/confirm-dialog";
import { FormField } from "@/components/forms/form-field";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Button, buttonVariants } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import {
  useActiveTenant,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import { PageNotFoundState } from "@/features/auth/components/auth-states";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { ROLE_LABELS } from "@/features/tenant-admin/components/role-labels";
import { RoleBadges, StatusBadge } from "@/features/tenant-admin/components/tenant-users-page";
import { useFieldError } from "@/features/tenant-admin/components/use-field-error";
import {
  useSetMembershipEnabled,
  useSetTenantUserRole,
  useTenantUser,
  useUpdateTutorProfile,
} from "@/hooks/tenant-admin/use-tenant-users";
import { ApiError } from "@/lib/api/api-error";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { publicIdSchema } from "@/lib/auth/schemas";
import { tenantWorkspacePath } from "@/lib/auth/workspaces";
import {
  MANAGEABLE_TENANT_ROLES,
  tutorProfileFormSchema,
  type ManageableTenantRole,
} from "@/lib/tenant-admin/schemas";
import { useLocale } from "@/providers/locale-provider";
import type { TenantUser, TutorProfileFormValues, TutorProfileInput } from "@/types/tenant-admin";

function DetailCard({
  title,
  description,
  children,
}: {
  title: string;
  description?: string;
  children: ReactNode;
}) {
  return (
    <Card>
      <CardHeader>
        <CardTitle>
          <h2 className="text-lg font-semibold">{title}</h2>
        </CardTitle>
        {description && <CardDescription>{description}</CardDescription>}
      </CardHeader>
      <CardContent className="space-y-4">{children}</CardContent>
    </Card>
  );
}

function AccountCard({ user }: { user: TenantUser }) {
  const { t, locale } = useLocale();
  const date = (value: string | null) =>
    value
      ? new Intl.DateTimeFormat(locale === "si" ? "si-LK" : "en-GB", {
          dateStyle: "medium",
        }).format(new Date(value))
      : "—";

  return (
    <DetailCard title={t("tenantUsers.detail.account")}>
      <dl className="grid gap-4 text-sm sm:grid-cols-2">
        <div>
          <dt className="text-muted-foreground">{t("tenantUsers.fields.email")}</dt>
          <dd className="break-all">{user.email}</dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("tenantUsers.fields.status")}</dt>
          <dd>
            <StatusBadge user={user} />
          </dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("tenantUsers.fields.joined")}</dt>
          <dd>{date(user.joined_at)}</dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("tenantUsers.fields.password")}</dt>
          <dd>
            {user.password_change_pending
              ? t("tenantUsers.detail.passwordPending")
              : t("tenantUsers.detail.passwordSet")}
          </dd>
        </div>
      </dl>
      <p className="text-xs text-muted-foreground">{t("tenantUsers.detail.globalAccountNotice")}</p>
    </DetailCard>
  );
}

function ProfileCard({ user, canManage }: { user: TenantUser; canManage: boolean }) {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const mutation = useUpdateTutorProfile(user.membership_public_id);
  const values = useMemo<TutorProfileFormValues>(
    () => ({
      display_name: user.tutor_profile?.display_name ?? user.name,
      contact_phone: user.tutor_profile?.contact_phone ?? "",
      bio: user.tutor_profile?.bio ?? "",
    }),
    [user],
  );

  const form = useForm<TutorProfileFormValues, unknown, TutorProfileInput>({
    resolver: zodResolver(tutorProfileFormSchema),
    values,
  });
  const errors = form.formState.errors;
  const applicable = user.roles.some((role) => role === "tutor" || role === "tenant_owner");

  if (!applicable) {
    return null;
  }

  return (
    <DetailCard
      title={t("tenantUsers.detail.profile")}
      description={t("tenantUsers.detail.profileHint")}
    >
      <form
        noValidate
        className="space-y-4"
        onSubmit={form.handleSubmit((input) =>
          mutation.mutate(input, {
            onSuccess: () => toast.success(t("tenantUsers.detail.profileSaved")),
          }),
        )}
      >
        <fieldset disabled={!canManage || mutation.isPending} className="space-y-4">
          <FormField
            label={t("tenantUsers.fields.displayName")}
            error={fieldError(errors.display_name?.message)}
          >
            {(control) => <Input {...control} {...form.register("display_name")} />}
          </FormField>
          <FormField
            label={t("tenantUsers.fields.contactPhone")}
            error={fieldError(errors.contact_phone?.message)}
          >
            {(control) => <Input {...control} type="tel" {...form.register("contact_phone")} />}
          </FormField>
          <FormField label={t("tenantUsers.fields.bio")} error={fieldError(errors.bio?.message)}>
            {(control) => <Textarea {...control} rows={3} {...form.register("bio")} />}
          </FormField>
        </fieldset>
        <MutationError error={mutation.error} />
        {canManage && (
          <div className="flex justify-end">
            <Button type="submit" disabled={mutation.isPending}>
              {mutation.isPending && (
                <LoaderCircle
                  aria-hidden="true"
                  className="animate-spin motion-reduce:animate-none"
                />
              )}
              {t("tenantSettings.save")}
            </Button>
          </div>
        )}
      </form>
    </DetailCard>
  );
}

function RolesCard({ user, canManage }: { user: TenantUser; canManage: boolean }) {
  const { t } = useLocale();
  const mutation = useSetTenantUserRole(user.membership_public_id);
  const [pending, setPending] = useState<{ role: ManageableTenantRole; assigned: boolean } | null>(
    null,
  );
  const active = user.membership_status === "active" && user.account_status === "active";

  const run = (role: ManageableTenantRole, assigned: boolean) =>
    mutation.mutate(
      { role, assigned },
      {
        onSuccess: () => toast.success(t("tenantUsers.roles.updated")),
        onSettled: () => setPending(null),
      },
    );

  return (
    <DetailCard
      title={t("tenantUsers.detail.roles")}
      description={t("tenantUsers.detail.rolesHint")}
    >
      <RoleBadges user={user} />
      {user.roles.includes("student") && (
        <p className="text-xs text-muted-foreground">{t("tenantUsers.detail.studentRoleNotice")}</p>
      )}
      {canManage && (
        <ul className="space-y-2">
          {MANAGEABLE_TENANT_ROLES.map((role) => {
            const has = user.roles.includes(role);
            const isOwnOwnerRole = role === "tenant_owner" && has && user.is_current_user;
            const disabled = mutation.isPending || isOwnOwnerRole || (!has && !active);

            return (
              <li
                key={role}
                className="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3"
              >
                <div className="flex items-center gap-2">
                  <ShieldCheck aria-hidden="true" className="size-4 text-muted-foreground" />
                  <span className="text-sm font-medium">{t(ROLE_LABELS[role])}</span>
                </div>
                <Button
                  type="button"
                  size="sm"
                  variant={has ? "outline" : "secondary"}
                  disabled={disabled}
                  title={isOwnOwnerRole ? t("tenantAdmin.errors.selfDemotion") : undefined}
                  onClick={() => setPending({ role, assigned: !has })}
                >
                  {has
                    ? t("tenantUsers.roles.remove", { role: t(ROLE_LABELS[role]) })
                    : t("tenantUsers.roles.assign", { role: t(ROLE_LABELS[role]) })}
                </Button>
              </li>
            );
          })}
        </ul>
      )}
      <MutationError error={mutation.error} />
      <ConfirmDialog
        open={pending !== null}
        onOpenChange={(open) => {
          if (!open) setPending(null);
        }}
        pending={mutation.isPending}
        destructive={pending?.assigned === false}
        title={
          pending?.assigned
            ? t("tenantUsers.roles.confirmAssignTitle")
            : t("tenantUsers.roles.confirmRemoveTitle")
        }
        description={
          pending
            ? t(
                pending.assigned
                  ? "tenantUsers.roles.confirmAssignDescription"
                  : "tenantUsers.roles.confirmRemoveDescription",
                { role: t(ROLE_LABELS[pending.role]), name: user.name },
              )
            : ""
        }
        confirmLabel={
          pending?.assigned
            ? t("tenantUsers.roles.confirmAssign")
            : t("tenantUsers.roles.confirmRemove")
        }
        onConfirm={() => {
          if (pending) run(pending.role, pending.assigned);
        }}
      />
    </DetailCard>
  );
}

function MembershipCard({ user, canManage }: { user: TenantUser; canManage: boolean }) {
  const { t } = useLocale();
  const mutation = useSetMembershipEnabled(user.membership_public_id);
  // The confirmed action is fixed when the dialog opens, so the dialog does
  // not change its wording when the membership status updates.
  const [action, setAction] = useState<"disable" | "enable" | null>(null);
  const active = user.membership_status === "active";
  const disabling = action === "disable";

  if (!canManage) {
    return null;
  }

  const run = (reason: string) => {
    if (!action) return;

    mutation.mutate(
      { enabled: action === "enable", reason },
      {
        onSuccess: () =>
          toast.success(
            disabling ? t("tenantUsers.membership.disabled") : t("tenantUsers.membership.enabled"),
          ),
        onSettled: () => setAction(null),
      },
    );
  };

  return (
    <DetailCard
      title={t("tenantUsers.detail.membership")}
      description={t("tenantUsers.detail.membershipHint")}
    >
      {user.is_current_user ? (
        <p className="text-sm text-muted-foreground">{t("tenantAdmin.errors.selfDisable")}</p>
      ) : (
        <Button
          type="button"
          variant={active ? "destructive" : "default"}
          disabled={mutation.isPending}
          onClick={() => setAction(active ? "disable" : "enable")}
        >
          {active ? <UserX aria-hidden="true" /> : <UserCheck aria-hidden="true" />}
          {active ? t("tenantUsers.membership.disable") : t("tenantUsers.membership.enable")}
        </Button>
      )}
      <MutationError error={mutation.error} />
      <ConfirmDialog
        open={action !== null}
        onOpenChange={(open) => {
          if (!open) setAction(null);
        }}
        pending={mutation.isPending}
        destructive={disabling}
        withReason={disabling}
        title={
          disabling
            ? t("tenantUsers.membership.confirmDisableTitle")
            : t("tenantUsers.membership.confirmEnableTitle")
        }
        description={
          disabling
            ? t("tenantUsers.membership.confirmDisableDescription", { name: user.name })
            : t("tenantUsers.membership.confirmEnableDescription", { name: user.name })
        }
        confirmLabel={
          disabling ? t("tenantUsers.membership.disable") : t("tenantUsers.membership.enable")
        }
        onConfirm={(reason) => run(reason)}
      />
    </DetailCard>
  );
}

export function TenantUserDetailPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const canManage = useTenantPermission("tenant.users.manage");
  const params = useParams<{ membershipId: string }>();
  const membershipId = publicIdSchema.safeParse(params.membershipId).success
    ? params.membershipId
    : "";
  const user = useTenantUser(membershipId);

  if (!context) {
    return null;
  }

  const backLink = (
    <Link
      href={tenantWorkspacePath(context.tenant.slug, "owner", "tutors")}
      className={buttonVariants({ variant: "outline" })}
    >
      <ArrowLeft aria-hidden="true" />
      {t("tenantUsers.detail.back")}
    </Link>
  );

  if (membershipId === "" || (user.error instanceof ApiError && user.error.status === 404)) {
    return (
      <PageContainer>
        <PageNotFoundState />
        <div className="flex justify-center">{backLink}</div>
      </PageContainer>
    );
  }

  let content: ReactNode;

  if (user.isPending) {
    content = <LoadingState message={t("tenantUsers.loadingOne")} />;
  } else if (user.isError || !user.data) {
    const message = getLoadErrorMessage(user.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void user.refetch()}
      />
    );
  } else if (user.data.roles.includes("student")) {
    // Student status, roles and access are managed together in the student
    // module (AIT-021); the backend refuses these changes here.
    content = (
      <div className="space-y-6">
        <AccountCard user={user.data} />
        <p className="text-sm text-muted-foreground">{t("tenantAdmin.errors.studentMembership")}</p>
        <Link
          href={tenantWorkspacePath(context.tenant.slug, "owner", "students")}
          className={buttonVariants({ variant: "outline" })}
        >
          {t("navigation.students")}
        </Link>
      </div>
    );
  } else {
    content = (
      <div className="space-y-6">
        <AccountCard user={user.data} />
        <ProfileCard user={user.data} canManage={canManage} />
        <RolesCard user={user.data} canManage={canManage} />
        <MembershipCard user={user.data} canManage={canManage} />
      </div>
    );
  }

  return (
    <PageContainer className="max-w-3xl">
      <PageHeader
        title={user.data?.name ?? t("tenantUsers.detail.title")}
        description={user.data?.is_current_user ? t("tenantUsers.detail.you") : undefined}
        actions={backLink}
      />
      {content}
    </PageContainer>
  );
}
