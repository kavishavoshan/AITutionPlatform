"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useState, type ReactNode } from "react";
import { ArrowLeft, LoaderCircle, Pencil, Search, UserPlus } from "lucide-react";
import { toast } from "sonner";

import { DataPagination } from "@/components/common/pagination/data-pagination";
import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { ConfirmDialog } from "@/components/forms/confirm-dialog";
import { NativeSelect } from "@/components/forms/native-select";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Button, buttonVariants } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import {
  EnrollmentStatusBadge,
  RecordStatusBadge,
  useFormatDate,
} from "@/features/academics/components/academic-badges";
import {
  ClassFormDialog,
  useActiveTutorOptions,
} from "@/features/academics/components/class-form-dialog";
import { TutorName } from "@/features/academics/components/classes-page";
import { SectionCard } from "@/features/academics/components/student-detail-page";
import {
  useActiveTenant,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import { PageNotFoundState } from "@/features/auth/components/auth-states";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import {
  useClass,
  useEndEnrollment,
  useEnrollStudents,
  useRoster,
  useSetClassActive,
  useSetClassTutor,
  useStudents,
} from "@/hooks/academics/use-academics";
import { useDebouncedSearch } from "@/hooks/academics/use-debounced-search";
import { ApiError } from "@/lib/api/api-error";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { publicIdSchema } from "@/lib/auth/schemas";
import { isTenantWorkspace, tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import type { Classroom, RosterEntry, StudentListFilters } from "@/types/academics";

/** Backend limit per enrollment request (EnrollmentService::MAX_BATCH). */
const MAX_ENROLL_BATCH = 500;

function OverviewCard({
  classroom,
  canAdminister,
}: {
  classroom: Classroom;
  canAdminister: boolean;
}) {
  const { t } = useLocale();
  const mutation = useSetClassActive(classroom.public_id);
  const [editing, setEditing] = useState(false);
  const [statusAction, setStatusAction] = useState<boolean | null>(null);
  const [lastAction, setLastAction] = useState(false);
  const active = classroom.status === "active";

  return (
    <SectionCard title={t("classes.detail.overview")}>
      <dl className="grid gap-4 text-sm sm:grid-cols-2">
        <div>
          <dt className="text-muted-foreground">{t("classes.fields.subject")}</dt>
          <dd>
            {classroom.subject.name}{" "}
            <span className="font-mono text-xs">({classroom.subject.code})</span>
          </dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("classes.fields.status")}</dt>
          <dd>
            <RecordStatusBadge status={classroom.status} />
          </dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("classes.fields.academicYear")}</dt>
          <dd>{classroom.academic_year}</dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("classes.fields.gradeLevel")}</dt>
          <dd>{classroom.grade_level ?? "—"}</dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("classes.fields.tutor")}</dt>
          <dd>
            <TutorName classroom={classroom} />
          </dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t("classes.fields.students")}</dt>
          <dd>{classroom.active_student_count}</dd>
        </div>
      </dl>
      {classroom.description && (
        <p className="text-sm whitespace-pre-line">{classroom.description}</p>
      )}
      {canAdminister && (
        <div className="flex flex-wrap gap-2">
          <Button type="button" variant="outline" onClick={() => setEditing(true)}>
            <Pencil aria-hidden="true" />
            {t("classes.edit")}
          </Button>
          <Button
            type="button"
            variant={active ? "destructive" : "default"}
            onClick={() => {
              setStatusAction(!active);
              setLastAction(!active);
            }}
          >
            {active ? t("academics.deactivate") : t("academics.activate")}
          </Button>
        </div>
      )}
      <MutationError error={mutation.error} />
      {editing && (
        <ClassFormDialog
          classroom={classroom}
          open
          onOpenChange={(open) => {
            if (!open) setEditing(false);
          }}
        />
      )}
      <ConfirmDialog
        open={statusAction !== null}
        onOpenChange={(open) => {
          if (!open) setStatusAction(null);
        }}
        pending={mutation.isPending}
        destructive={!lastAction}
        title={lastAction ? t("classes.confirmActivateTitle") : t("classes.confirmDeactivateTitle")}
        description={
          lastAction
            ? t("classes.confirmActivateDescription", { name: classroom.name })
            : t("classes.confirmDeactivateDescription", { name: classroom.name })
        }
        confirmLabel={lastAction ? t("academics.activate") : t("academics.deactivate")}
        onConfirm={() => {
          if (statusAction === null) return;
          mutation.mutate(statusAction, {
            onSuccess: () => {
              setStatusAction(null);
              toast.success(t("classes.saved"));
            },
            onError: () => setStatusAction(null),
          });
        }}
      />
    </SectionCard>
  );
}

function TutorCard({ classroom }: { classroom: Classroom }) {
  const { t } = useLocale();
  const mutation = useSetClassTutor(classroom.public_id);
  const tutors = useActiveTutorOptions(true);
  const [selected, setSelected] = useState(classroom.tutor?.membership_public_id ?? "");
  const [confirmRemove, setConfirmRemove] = useState(false);

  return (
    <SectionCard title={t("classes.tutor.title")} description={t("classes.tutor.hint")}>
      <div className="grid gap-2 sm:grid-cols-[1fr_auto]">
        <div>
          <Label htmlFor="class-tutor" className="sr-only">
            {t("classes.fields.tutor")}
          </Label>
          <NativeSelect
            id="class-tutor"
            value={selected}
            disabled={mutation.isPending}
            onChange={(event) => setSelected(event.target.value)}
          >
            <option value="">{t("classes.form.chooseTutor")}</option>
            {tutors.options.map((tutor) => (
              <option key={tutor.membership_public_id} value={tutor.membership_public_id}>
                {tutor.name}
              </option>
            ))}
          </NativeSelect>
        </div>
        <Button
          type="button"
          disabled={
            mutation.isPending ||
            selected === "" ||
            selected === (classroom.tutor?.membership_public_id ?? "")
          }
          onClick={() =>
            mutation.mutate(selected, {
              onSuccess: () => toast.success(t("classes.tutor.assigned")),
            })
          }
        >
          {mutation.isPending && (
            <LoaderCircle aria-hidden="true" className="animate-spin motion-reduce:animate-none" />
          )}
          {t("classes.tutor.assign")}
        </Button>
      </div>
      {tutors.isSuccess && tutors.options.length === 0 && (
        <p className="text-sm text-muted-foreground">{t("classes.tutor.none")}</p>
      )}
      {classroom.tutor && (
        <Button type="button" variant="outline" onClick={() => setConfirmRemove(true)}>
          {t("classes.tutor.remove")}
        </Button>
      )}
      <MutationError error={mutation.error} />
      <ConfirmDialog
        open={confirmRemove}
        onOpenChange={setConfirmRemove}
        pending={mutation.isPending}
        destructive
        title={t("classes.tutor.confirmRemoveTitle")}
        description={t("classes.tutor.confirmRemoveDescription", {
          name: classroom.tutor?.name ?? "",
        })}
        confirmLabel={t("classes.tutor.remove")}
        onConfirm={() =>
          mutation.mutate(null, {
            onSuccess: () => {
              setConfirmRemove(false);
              setSelected("");
              toast.success(t("classes.tutor.removed"));
            },
            onError: () => setConfirmRemove(false),
          })
        }
      />
    </SectionCard>
  );
}

function EnrollDialog({
  classroom,
  open,
  onOpenChange,
}: {
  classroom: Classroom;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const { t } = useLocale();
  const mutation = useEnrollStudents(classroom.public_id);
  const [filters, setFilters] = useState<StudentListFilters>({
    search: "",
    status: "active",
    page: 1,
    notInClassId: classroom.public_id,
  });
  const [searchInput, setSearchInput] = useDebouncedSearch(setFilters);
  // Selection survives paging and searching.
  const [selected, setSelected] = useState<Map<string, string>>(new Map());
  const candidates = useStudents(filters, open);
  const pageStudents = candidates.data?.students ?? [];
  const allOnPageSelected =
    pageStudents.length > 0 && pageStudents.every((student) => selected.has(student.public_id));

  const toggle = (publicId: string, name: string, checked: boolean) =>
    setSelected((current) => {
      const next = new Map(current);
      if (checked && next.size < MAX_ENROLL_BATCH) next.set(publicId, name);
      if (!checked) next.delete(publicId);
      return next;
    });

  const close = () => {
    mutation.reset();
    setSelected(new Map());
    onOpenChange(false);
  };

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!next && !mutation.isPending) close();
      }}
    >
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>{t("classes.enroll.title", { name: classroom.name })}</DialogTitle>
          <DialogDescription>{t("classes.enroll.description")}</DialogDescription>
        </DialogHeader>
        <div className="relative">
          <Label htmlFor="enroll-search" className="sr-only">
            {t("students.filters.search")}
          </Label>
          <Search
            aria-hidden="true"
            className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
          />
          <Input
            id="enroll-search"
            type="search"
            className="h-9 pl-8"
            maxLength={100}
            placeholder={t("students.filters.search")}
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
          />
        </div>
        {candidates.isPending ? (
          <LoadingState message={t("students.loading")} />
        ) : candidates.isError ? (
          <ErrorState
            message={t(getLoadErrorMessage(candidates.error).key)}
            onRetry={() => void candidates.refetch()}
          />
        ) : pageStudents.length === 0 ? (
          <EmptyState
            title={t("classes.enroll.noneTitle")}
            description={t("classes.enroll.noneDescription")}
          />
        ) : (
          <div className="space-y-2" aria-busy={candidates.isFetching}>
            <label className="flex items-center gap-2 text-sm font-medium">
              <Checkbox
                checked={allOnPageSelected}
                onCheckedChange={(checked) =>
                  pageStudents.forEach((student) =>
                    toggle(student.public_id, student.name, checked === true),
                  )
                }
              />
              {t("classes.enroll.selectPage")}
            </label>
            <ul className="divide-y rounded-lg border">
              {pageStudents.map((student) => (
                <li key={student.public_id}>
                  <label className="flex items-center gap-3 p-2 text-sm">
                    <Checkbox
                      checked={selected.has(student.public_id)}
                      onCheckedChange={(checked) =>
                        toggle(student.public_id, student.name, checked === true)
                      }
                    />
                    <span className="min-w-0 flex-1 truncate">{student.name}</span>
                    <span className="font-mono text-xs text-muted-foreground">
                      {student.student_code}
                    </span>
                  </label>
                </li>
              ))}
            </ul>
            {candidates.data && (
              <DataPagination
                pagination={candidates.data.pagination}
                disabled={candidates.isFetching}
                onPageChange={(page) => setFilters((current) => ({ ...current, page }))}
              />
            )}
          </div>
        )}
        <p aria-live="polite" className="text-sm">
          {t("classes.enroll.selected", { count: selected.size })}
        </p>
        <MutationError error={mutation.error} />
        <DialogFooter>
          <Button type="button" variant="outline" disabled={mutation.isPending} onClick={close}>
            {t("common.cancel")}
          </Button>
          <Button
            type="button"
            disabled={mutation.isPending || selected.size === 0}
            onClick={() =>
              mutation.mutate([...selected.keys()], {
                onSuccess: (result) => {
                  toast.success(
                    t("classes.enroll.done", {
                      enrolled: result.enrolled_count,
                      already: result.already_enrolled_count,
                    }),
                  );
                  close();
                },
              })
            }
          >
            {mutation.isPending && (
              <LoaderCircle
                aria-hidden="true"
                className="animate-spin motion-reduce:animate-none"
              />
            )}
            {t("classes.enroll.submit", { count: selected.size })}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function RosterCard({
  classroom,
  canAdminister,
}: {
  classroom: Classroom;
  canAdminister: boolean;
}) {
  const { t } = useLocale();
  const date = useFormatDate();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const [status, setStatus] = useState<"all" | "active" | "ended">("active");
  const [page, setPage] = useState(1);
  const [enrolling, setEnrolling] = useState(false);
  const [ending, setEnding] = useState<RosterEntry | null>(null);
  const [lastEnding, setLastEnding] = useState<RosterEntry | null>(null);
  const roster = useRoster(classroom.public_id, status, page);
  const endMutation = useEndEnrollment(classroom.public_id);

  const studentHref = (publicId: string) =>
    context
      ? `${tenantWorkspacePath(context.tenant.slug, workspace, "students")}/${encodeURIComponent(publicId)}`
      : "#";

  let content: ReactNode;

  if (roster.isPending) {
    content = <LoadingState message={t("classes.roster.loading")} />;
  } else if (roster.isError || !roster.data) {
    const message = getLoadErrorMessage(roster.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void roster.refetch()}
      />
    );
  } else if (roster.data.entries.length === 0) {
    content = (
      <EmptyState
        title={t("classes.roster.emptyTitle")}
        description={t("classes.roster.emptyDescription")}
      />
    );
  } else {
    content = (
      <div className="space-y-2" aria-busy={roster.isFetching}>
        <div className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>{t("students.fields.code")}</TableHead>
                <TableHead>{t("students.fields.name")}</TableHead>
                <TableHead>{t("classes.roster.enrollment")}</TableHead>
                <TableHead className="hidden sm:table-cell">{t("classes.roster.dates")}</TableHead>
                {canAdminister && (
                  <TableHead>
                    <span className="sr-only">{t("subjects.actions")}</span>
                  </TableHead>
                )}
              </TableRow>
            </TableHeader>
            <TableBody>
              {roster.data.entries.map((entry) => (
                <TableRow key={`${entry.student.public_id}-${entry.enrolled_at}`}>
                  <TableCell className="font-mono text-xs">{entry.student.student_code}</TableCell>
                  <TableCell>
                    <Link
                      href={studentHref(entry.student.public_id)}
                      className="underline-offset-4 hover:underline"
                    >
                      {entry.student.name}
                    </Link>
                    {entry.student.status === "inactive" && (
                      <span className="ms-2 text-xs text-muted-foreground">
                        ({t("academics.status.inactive")})
                      </span>
                    )}
                  </TableCell>
                  <TableCell>
                    <EnrollmentStatusBadge status={entry.status} />
                  </TableCell>
                  <TableCell className="hidden text-sm sm:table-cell">
                    {date(entry.enrolled_at)}
                    {entry.ended_at && ` – ${date(entry.ended_at)}`}
                  </TableCell>
                  {canAdminister && (
                    <TableCell className="text-end">
                      {entry.status === "active" && (
                        <Button
                          type="button"
                          variant="ghost"
                          size="sm"
                          onClick={() => {
                            setEnding(entry);
                            setLastEnding(entry);
                          }}
                        >
                          {t("classes.roster.end")}
                        </Button>
                      )}
                    </TableCell>
                  )}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
        <DataPagination
          pagination={roster.data.pagination}
          disabled={roster.isFetching}
          onPageChange={setPage}
        />
      </div>
    );
  }

  return (
    <SectionCard title={t("classes.roster.title")} description={t("classes.roster.hint")}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        {/* Enrollment history is visible to administrators only (backend enforced). */}
        <div className={canAdminister ? undefined : "hidden"}>
          <Label htmlFor="roster-status" className="sr-only">
            {t("classes.roster.enrollment")}
          </Label>
          <NativeSelect
            id="roster-status"
            value={status}
            onChange={(event) => {
              const value = event.target.value;
              if (value === "all" || value === "active" || value === "ended") {
                setStatus(value);
                setPage(1);
              }
            }}
          >
            <option value="active">{t("academics.enrollment.active")}</option>
            <option value="ended">{t("academics.enrollment.ended")}</option>
            <option value="all">{t("classes.roster.all")}</option>
          </NativeSelect>
        </div>
        {canAdminister && (
          <Button
            type="button"
            disabled={classroom.status !== "active"}
            onClick={() => setEnrolling(true)}
          >
            <UserPlus aria-hidden="true" />
            {t("classes.enroll.open")}
          </Button>
        )}
      </div>
      {canAdminister && classroom.status !== "active" && (
        <p className="text-sm text-muted-foreground">{t("classes.enroll.inactiveHint")}</p>
      )}
      {content}
      <MutationError error={endMutation.error} />
      {enrolling && <EnrollDialog classroom={classroom} open onOpenChange={setEnrolling} />}
      <ConfirmDialog
        open={ending !== null}
        onOpenChange={(open) => {
          if (!open) setEnding(null);
        }}
        pending={endMutation.isPending}
        destructive
        withReason
        title={t("classes.roster.confirmEndTitle")}
        description={t("classes.roster.confirmEndDescription", {
          name: lastEnding?.student.name ?? "",
        })}
        confirmLabel={t("classes.roster.end")}
        onConfirm={(reason) => {
          if (!ending) return;
          endMutation.mutate(
            { studentPublicId: ending.student.public_id, reason },
            {
              onSuccess: () => {
                setEnding(null);
                toast.success(t("classes.roster.ended"));
              },
              onError: () => setEnding(null),
            },
          );
        }}
      />
    </SectionCard>
  );
}

export function ClassDetailPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string; classId: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const validId = publicIdSchema.safeParse(params.classId).success;
  const canAdminister = useTenantPermission("academics.administer");
  const classroom = useClass(validId ? params.classId : "");

  if (!context) {
    return null;
  }

  const back = (
    <Link
      href={tenantWorkspacePath(context.tenant.slug, workspace, "classes")}
      className={buttonVariants({ variant: "outline" })}
    >
      <ArrowLeft aria-hidden="true" />
      {t("classes.back")}
    </Link>
  );

  if (!validId || (classroom.error instanceof ApiError && classroom.error.status === 404)) {
    return (
      <PageContainer>
        <PageNotFoundState />
        {back}
      </PageContainer>
    );
  }

  if (classroom.isPending) {
    return (
      <PageContainer>
        <LoadingState message={t("classes.loading")} />
      </PageContainer>
    );
  }

  if (classroom.isError || !classroom.data) {
    const message = getLoadErrorMessage(classroom.error);

    return (
      <PageContainer>
        <ErrorState
          message={t(message.key, message.params)}
          requestId={message.requestId}
          onRetry={() => void classroom.refetch()}
        />
      </PageContainer>
    );
  }

  const data = classroom.data;

  return (
    <PageContainer>
      <PageHeader title={data.name} description={data.code} actions={back} />
      <div className="grid gap-6 lg:grid-cols-2">
        <OverviewCard classroom={data} canAdminister={canAdminister} />
        {canAdminister && (
          <TutorCard key={data.tutor?.membership_public_id ?? "none"} classroom={data} />
        )}
      </div>
      <RosterCard classroom={data} canAdminister={canAdminister} />
    </PageContainer>
  );
}
