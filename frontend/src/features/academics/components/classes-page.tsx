"use client";

import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { useState, type ReactNode } from "react";
import { Plus, Search } from "lucide-react";

import { DataPagination } from "@/components/common/pagination/data-pagination";
import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { NativeSelect } from "@/components/forms/native-select";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Button } from "@/components/ui/button";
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
import { RecordStatusBadge } from "@/features/academics/components/academic-badges";
import { ClassFormDialog } from "@/features/academics/components/class-form-dialog";
import {
  useActiveTenant,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import { useClasses, useSubjects } from "@/hooks/academics/use-academics";
import { useDebouncedSearch } from "@/hooks/academics/use-debounced-search";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { isTenantWorkspace, tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import type { ClassListFilters, Classroom } from "@/types/academics";

export function TutorName({ classroom }: { classroom: Classroom }) {
  const { t } = useLocale();

  if (!classroom.tutor) {
    return <span className="text-muted-foreground">{t("classes.noTutor")}</span>;
  }

  return (
    <span>
      {classroom.tutor.name}
      {classroom.tutor.eligible === false && (
        <span className="ms-1 text-xs text-destructive">({t("classes.tutorIneligible")})</span>
      )}
    </span>
  );
}

/**
 * Classes for owners (every class) and tutors (their assigned classes only).
 */
export function ClassesPage() {
  const { t } = useLocale();
  const router = useRouter();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const canAdminister = useTenantPermission("academics.administer");
  const [filters, setFilters] = useState<ClassListFilters>({
    search: "",
    status: "all",
    subjectId: "",
    page: 1,
  });
  const [searchInput, setSearchInput] = useDebouncedSearch(setFilters);
  const [creating, setCreating] = useState(false);
  const classes = useClasses(filters);
  const subjects = useSubjects({ search: "", status: "all", page: 1 }, canAdminister, 100);

  if (!context) {
    return null;
  }

  const base = tenantWorkspacePath(context.tenant.slug, workspace, "classes");
  const detailHref = (classroom: Classroom) => `${base}/${encodeURIComponent(classroom.public_id)}`;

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
  } else if (classes.data.classes.length === 0) {
    content = (
      <EmptyState
        title={t("classes.empty.title")}
        description={
          canAdminister ? t("classes.empty.description") : t("classes.empty.tutorDescription")
        }
      />
    );
  } else {
    content = (
      <div aria-busy={classes.isFetching} className="space-y-2">
        <ul className="space-y-3 md:hidden" aria-label={t("classes.listLabel")}>
          {classes.data.classes.map((classroom) => (
            <li key={classroom.public_id}>
              <Link
                href={detailHref(classroom)}
                className="block space-y-1 rounded-lg border p-3 outline-none hover:bg-muted/50 focus-visible:ring-3 focus-visible:ring-ring/50"
              >
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0">
                    <p className="truncate font-medium">{classroom.name}</p>
                    <p className="font-mono text-xs text-muted-foreground">{classroom.code}</p>
                  </div>
                  <RecordStatusBadge status={classroom.status} />
                </div>
                <p className="text-xs text-muted-foreground">
                  {classroom.subject.name} · {classroom.academic_year} ·{" "}
                  {t("classes.studentCount", { count: classroom.active_student_count })}
                </p>
              </Link>
            </li>
          ))}
        </ul>
        <div className="hidden md:block">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>{t("classes.fields.name")}</TableHead>
                <TableHead>{t("classes.fields.subject")}</TableHead>
                <TableHead>{t("classes.fields.academicYear")}</TableHead>
                <TableHead>{t("classes.fields.tutor")}</TableHead>
                <TableHead>{t("classes.fields.students")}</TableHead>
                <TableHead>{t("classes.fields.status")}</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {classes.data.classes.map((classroom) => (
                <TableRow key={classroom.public_id}>
                  <TableCell>
                    <Link
                      href={detailHref(classroom)}
                      className="font-medium underline-offset-4 outline-none hover:underline focus-visible:ring-3 focus-visible:ring-ring/50"
                    >
                      {classroom.name}
                    </Link>
                    <p className="font-mono text-xs text-muted-foreground">{classroom.code}</p>
                  </TableCell>
                  <TableCell>{classroom.subject.name}</TableCell>
                  <TableCell>{classroom.academic_year}</TableCell>
                  <TableCell>
                    <TutorName classroom={classroom} />
                  </TableCell>
                  <TableCell>{classroom.active_student_count}</TableCell>
                  <TableCell>
                    <RecordStatusBadge status={classroom.status} />
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
        <DataPagination
          pagination={classes.data.pagination}
          disabled={classes.isFetching}
          onPageChange={(page) => setFilters((current) => ({ ...current, page }))}
        />
      </div>
    );
  }

  return (
    <PageContainer>
      <PageHeader
        title={canAdminister ? t("classes.title") : t("classes.tutorTitle")}
        description={canAdminister ? t("classes.subtitle") : t("classes.tutorSubtitle")}
        actions={
          canAdminister ? (
            <Button type="button" onClick={() => setCreating(true)}>
              <Plus aria-hidden="true" />
              {t("classes.create")}
            </Button>
          ) : undefined
        }
      />
      <div role="search" className="grid gap-3 sm:grid-cols-[1fr_auto_auto]">
        <div className="relative">
          <Label htmlFor="class-search" className="sr-only">
            {t("classes.search")}
          </Label>
          <Search
            aria-hidden="true"
            className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
          />
          <Input
            id="class-search"
            type="search"
            className="h-9 pl-8"
            maxLength={100}
            placeholder={t("classes.search")}
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
          />
        </div>
        {canAdminister && (
          <div>
            <Label htmlFor="class-subject" className="sr-only">
              {t("classes.fields.subject")}
            </Label>
            <NativeSelect
              id="class-subject"
              value={filters.subjectId}
              onChange={(event) =>
                setFilters((current) => ({ ...current, subjectId: event.target.value, page: 1 }))
              }
            >
              <option value="">{t("classes.filters.allSubjects")}</option>
              {(subjects.data?.subjects ?? []).map((subject) => (
                <option key={subject.public_id} value={subject.public_id}>
                  {subject.name}
                </option>
              ))}
            </NativeSelect>
          </div>
        )}
        <div>
          <Label htmlFor="class-status" className="sr-only">
            {t("classes.fields.status")}
          </Label>
          <NativeSelect
            id="class-status"
            value={filters.status}
            onChange={(event) => {
              const status = event.target.value;
              if (status === "all" || status === "active" || status === "inactive") {
                setFilters((current) => ({ ...current, status, page: 1 }));
              }
            }}
          >
            <option value="all">{t("academics.filters.allStatuses")}</option>
            <option value="active">{t("academics.status.active")}</option>
            <option value="inactive">{t("academics.status.inactive")}</option>
          </NativeSelect>
        </div>
      </div>
      {content}
      {creating && (
        <ClassFormDialog
          classroom={null}
          open
          onOpenChange={(open) => {
            if (!open) setCreating(false);
          }}
          onSaved={(saved) => router.push(detailHref(saved))}
        />
      )}
    </PageContainer>
  );
}
