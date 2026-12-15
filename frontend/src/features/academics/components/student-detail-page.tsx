"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useEffect, useMemo, useState, type ReactNode } from "react";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { ArrowLeft, KeyRound, LoaderCircle, UserCheck, UserX } from "lucide-react";
import { toast } from "sonner";

import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { ConfirmDialog } from "@/components/forms/confirm-dialog";
import { FormField } from "@/components/forms/form-field";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Button, buttonVariants } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import {
  EnrollmentStatusBadge,
  RecordStatusBadge,
  useFormatDate,
} from "@/features/academics/components/academic-badges";
import {
  useActiveTenant,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import { PageNotFoundState } from "@/features/auth/components/auth-states";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { TemporaryPasswordPanel } from "@/features/tenant-admin/components/temporary-password-panel";
import { useFieldError } from "@/features/tenant-admin/components/use-field-error";
import {
  useIssueTemporaryPassword,
  useSetStudentActive,
  useStudent,
  useStudentClasses,
  useUpdateStudent,
} from "@/hooks/academics/use-academics";
import { studentProfileFormSchema } from "@/lib/academics/schemas";
import { ApiError } from "@/lib/api/api-error";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { publicIdSchema } from "@/lib/auth/schemas";
import { isTenantWorkspace, tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import type {
  Student,
  StudentCredentials,
  StudentProfileFormValues,
  StudentProfileInput,
} from "@/types/academics";

export function SectionCard({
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

function Detail({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div>
      <dt className="text-muted-foreground">{label}</dt>
      <dd className="break-words">{children}</dd>
    </div>
  );
}

function OverviewCard({ student }: { student: Student }) {
  const { t } = useLocale();
  const date = useFormatDate();
  const full = student.visibility === "full";

  return (
    <SectionCard title={t("students.detail.overview")}>
      <dl className="grid gap-4 text-sm sm:grid-cols-2">
        <Detail label={t("students.fields.code")}>
          <span className="font-mono">{student.student_code}</span>
        </Detail>
        <Detail label={t("students.fields.status")}>
          <RecordStatusBadge status={student.status} />
        </Detail>
        <Detail label={t("students.fields.academicLevel")}>{student.academic_level ?? "—"}</Detail>
        <Detail label={t("students.fields.admittedOn")}>{date(student.admitted_on)}</Detail>
        {full && (
          <>
            <Detail label={t("students.fields.email")}>{student.email ?? "—"}</Detail>
            <Detail label={t("students.fields.contactPhone")}>
              {student.contact_phone ?? "—"}
            </Detail>
            <Detail label={t("students.fields.guardianContact")}>
              {student.guardian_contact ?? "—"}
            </Detail>
            <Detail label={t("students.fields.credentials")}>
              {!student.credentials_issued
                ? t("students.credentials.notIssued")
                : student.password_change_pending
                  ? t("students.credentials.pendingChange")
                  : t("students.credentials.active")}
            </Detail>
          </>
        )}
      </dl>
      {!full && (
        <p className="text-xs text-muted-foreground">{t("students.detail.limitedNotice")}</p>
      )}
    </SectionCard>
  );
}

function ProfileCard({ student }: { student: Student }) {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const mutation = useUpdateStudent(student.public_id);
  const values = useMemo<StudentProfileFormValues>(
    () => ({
      display_name: student.name,
      student_code: student.student_code,
      contact_phone: student.contact_phone ?? "",
      guardian_contact: student.guardian_contact ?? "",
      academic_level: student.academic_level ?? "",
      admitted_on: student.admitted_on ?? "",
    }),
    [student],
  );

  const form = useForm<StudentProfileFormValues, unknown, StudentProfileInput>({
    resolver: zodResolver(studentProfileFormSchema),
    values,
  });
  const errors = form.formState.errors;

  const field = (
    name: keyof StudentProfileFormValues,
    label: string,
    type = "text",
    description?: string,
  ) => (
    <FormField label={label} description={description} error={fieldError(errors[name]?.message)}>
      {(control) => <Input {...control} type={type} autoComplete="off" {...form.register(name)} />}
    </FormField>
  );

  return (
    <SectionCard
      title={t("students.detail.profile")}
      description={t("students.detail.profileHint")}
    >
      <form
        noValidate
        className="space-y-4"
        onSubmit={form.handleSubmit((input) =>
          mutation.mutate(input, {
            onSuccess: () => toast.success(t("students.detail.saved")),
          }),
        )}
      >
        <fieldset disabled={mutation.isPending} className="grid gap-4 sm:grid-cols-2">
          {field("display_name", t("students.fields.name"))}
          {field("student_code", t("students.fields.code"))}
          {field("academic_level", t("students.fields.academicLevel"))}
          {field("admitted_on", t("students.fields.admittedOn"), "date")}
          {field("contact_phone", t("students.fields.contactPhone"), "tel")}
          {field(
            "guardian_contact",
            t("students.fields.guardianContact"),
            "text",
            t("students.register.privacyNotice"),
          )}
        </fieldset>
        <MutationError error={mutation.error} />
        <Button type="submit" disabled={mutation.isPending || !form.formState.isDirty}>
          {mutation.isPending && (
            <LoaderCircle aria-hidden="true" className="animate-spin motion-reduce:animate-none" />
          )}
          {t("common.save")}
        </Button>
      </form>
    </SectionCard>
  );
}

function CredentialsDialog({
  student,
  open,
  onOpenChange,
}: {
  student: Student;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const { t } = useLocale();
  const mutation = useIssueTemporaryPassword(student.public_id);
  const [issued, setIssued] = useState<StudentCredentials | null>(null);
  const { reset: resetMutation } = mutation;

  // Leaving the page with the dialog open discards the password.
  useEffect(() => () => resetMutation(), [resetMutation]);

  const close = () => {
    setIssued(null);
    mutation.reset();
    onOpenChange(false);
  };

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!next && !mutation.isPending) close();
      }}
    >
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>{t("students.credentials.title")}</DialogTitle>
          <DialogDescription>
            {student.credentials_issued
              ? t("students.credentials.resetDescription")
              : t("students.credentials.issueDescription")}
          </DialogDescription>
        </DialogHeader>
        {issued ? (
          <TemporaryPasswordPanel
            title={t("students.credentials.issuedTitle", {
              name: issued.student.name,
              code: issued.student.student_code,
            })}
            password={issued.temporary_password}
          />
        ) : (
          <MutationError error={mutation.error} />
        )}
        <DialogFooter>
          {issued ? (
            <Button type="button" onClick={close}>
              {t("tenantUsers.create.done")}
            </Button>
          ) : (
            <>
              <Button type="button" variant="outline" disabled={mutation.isPending} onClick={close}>
                {t("common.cancel")}
              </Button>
              <Button
                type="button"
                disabled={mutation.isPending}
                onClick={() => mutation.mutate(undefined, { onSuccess: setIssued })}
              >
                {mutation.isPending && (
                  <LoaderCircle
                    aria-hidden="true"
                    className="animate-spin motion-reduce:animate-none"
                  />
                )}
                {t("students.credentials.confirm")}
              </Button>
            </>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function AccessCard({ student }: { student: Student }) {
  const { t } = useLocale();
  const mutation = useSetStudentActive(student.public_id);
  const [credentialsOpen, setCredentialsOpen] = useState(false);
  // The action is fixed when the dialog opens so its wording cannot flip
  // while the dialog closes after success.
  const [statusAction, setStatusAction] = useState<"activate" | "deactivate" | null>(null);
  const [lastAction, setLastAction] = useState<"activate" | "deactivate">("deactivate");
  const active = student.status === "active";
  const deactivating = lastAction === "deactivate";

  return (
    <SectionCard title={t("students.detail.access")} description={t("students.detail.accessHint")}>
      <div className="flex flex-wrap gap-2">
        <Button
          type="button"
          variant="outline"
          disabled={!active}
          onClick={() => setCredentialsOpen(true)}
        >
          <KeyRound aria-hidden="true" />
          {student.credentials_issued
            ? t("students.credentials.reset")
            : t("students.credentials.issue")}
        </Button>
        <Button
          type="button"
          variant={active ? "destructive" : "default"}
          onClick={() => {
            const action = active ? "deactivate" : "activate";
            setStatusAction(action);
            setLastAction(action);
          }}
        >
          {active ? <UserX aria-hidden="true" /> : <UserCheck aria-hidden="true" />}
          {active ? t("students.status.deactivate") : t("students.status.activate")}
        </Button>
      </div>
      {!active && (
        <p className="text-sm text-muted-foreground">{t("students.status.inactiveHint")}</p>
      )}
      <MutationError error={mutation.error} />

      <CredentialsDialog
        student={student}
        open={credentialsOpen}
        onOpenChange={setCredentialsOpen}
      />

      <ConfirmDialog
        open={statusAction !== null}
        onOpenChange={(open) => {
          if (!open) setStatusAction(null);
        }}
        pending={mutation.isPending}
        destructive={deactivating}
        withReason={deactivating}
        title={
          deactivating
            ? t("students.status.confirmDeactivateTitle")
            : t("students.status.confirmActivateTitle")
        }
        description={
          deactivating
            ? t("students.status.confirmDeactivateDescription", { name: student.name })
            : t("students.status.confirmActivateDescription", { name: student.name })
        }
        confirmLabel={
          deactivating ? t("students.status.deactivate") : t("students.status.activate")
        }
        onConfirm={(reason) => {
          if (statusAction === null) return;
          const activate = statusAction === "activate";
          mutation.mutate(
            { active: activate, reason },
            {
              onSuccess: () => {
                setStatusAction(null);
                toast.success(
                  activate ? t("students.status.activated") : t("students.status.deactivated"),
                );
              },
              onError: () => setStatusAction(null),
            },
          );
        }}
      />
    </SectionCard>
  );
}

function ClassesCard({ studentPublicId }: { studentPublicId: string }) {
  const { t } = useLocale();
  const date = useFormatDate();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const classes = useStudentClasses(studentPublicId);

  let content: ReactNode;

  if (classes.isPending) {
    content = <LoadingState message={t("classes.loading")} />;
  } else if (classes.isError || !classes.data) {
    const message = getLoadErrorMessage(classes.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void classes.refetch()}
      />
    );
  } else if (classes.data.length === 0) {
    content = (
      <EmptyState
        title={t("students.detail.noClasses")}
        description={t("students.detail.noClassesHint")}
      />
    );
  } else {
    content = (
      <ul className="divide-y rounded-lg border">
        {classes.data.map((enrollment) => (
          <li
            key={`${enrollment.class.public_id}-${enrollment.enrolled_at}`}
            className="flex flex-wrap items-center justify-between gap-2 p-3"
          >
            <div className="min-w-0">
              {context ? (
                <Link
                  href={`${tenantWorkspacePath(context.tenant.slug, workspace, "classes")}/${encodeURIComponent(enrollment.class.public_id)}`}
                  className="font-medium underline-offset-4 hover:underline"
                >
                  {enrollment.class.name}
                </Link>
              ) : (
                <span className="font-medium">{enrollment.class.name}</span>
              )}
              <p className="text-xs text-muted-foreground">
                {enrollment.class.subject.name} · {enrollment.class.academic_year} ·{" "}
                {t("students.detail.enrolledOn", { date: date(enrollment.enrolled_at) })}
                {enrollment.ended_at &&
                  ` · ${t("students.detail.endedOn", { date: date(enrollment.ended_at) })}`}
              </p>
            </div>
            <EnrollmentStatusBadge status={enrollment.status} />
          </li>
        ))}
      </ul>
    );
  }

  return <SectionCard title={t("students.detail.classes")}>{content}</SectionCard>;
}

export function StudentDetailPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string; studentId: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const validId = publicIdSchema.safeParse(params.studentId).success;
  const canAdminister = useTenantPermission("academics.administer");
  const student = useStudent(validId ? params.studentId : "");

  if (!context) {
    return null;
  }

  const backHref = tenantWorkspacePath(context.tenant.slug, workspace, "students");
  const back = (
    <Link href={backHref} className={buttonVariants({ variant: "outline" })}>
      <ArrowLeft aria-hidden="true" />
      {t("students.detail.back")}
    </Link>
  );

  if (!validId || (student.error instanceof ApiError && student.error.status === 404)) {
    return (
      <PageContainer>
        <PageNotFoundState />
        {back}
      </PageContainer>
    );
  }

  if (student.isPending) {
    return (
      <PageContainer>
        <LoadingState message={t("students.loading")} />
      </PageContainer>
    );
  }

  if (student.isError || !student.data) {
    const message = getLoadErrorMessage(student.error);

    return (
      <PageContainer>
        <ErrorState
          message={t(message.key, message.params)}
          requestId={message.requestId}
          onRetry={() => void student.refetch()}
        />
      </PageContainer>
    );
  }

  const data = student.data;

  return (
    <PageContainer>
      <PageHeader title={data.name} description={data.student_code} actions={back} />
      <div className="grid gap-6 lg:grid-cols-2">
        <OverviewCard student={data} />
        {canAdminister && data.visibility === "full" && <AccessCard student={data} />}
        {canAdminister && data.visibility === "full" && <ProfileCard student={data} />}
        <ClassesCard studentPublicId={data.public_id} />
      </div>
    </PageContainer>
  );
}
