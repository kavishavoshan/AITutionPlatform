"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useState, type ReactNode } from "react";
import { FileUp, Search } from "lucide-react";

import { DataPagination } from "@/components/common/pagination/data-pagination";
import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { NativeSelect } from "@/components/forms/native-select";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { buttonVariants } from "@/components/ui/button";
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
import { RegisterStudentDialog } from "@/features/academics/components/register-student-dialog";
import {
  useActiveTenant,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import { useStudents } from "@/hooks/academics/use-academics";
import { useDebouncedSearch } from "@/hooks/academics/use-debounced-search";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { isTenantWorkspace, tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import type { Student, StudentListFilters } from "@/types/academics";

/**
 * Student list for owners (all students, full details) and tutors (students
 * of their assigned classes, limited details). Scope is applied by the
 * backend; the interface only hides controls the user cannot use.
 */
export function StudentsPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const canAdminister = useTenantPermission("academics.administer");
  const [filters, setFilters] = useState<StudentListFilters>({
    search: "",
    status: "all",
    page: 1,
  });
  const [searchInput, setSearchInput] = useDebouncedSearch(setFilters);

  const students = useStudents(filters);

  if (!context) {
    return null;
  }

  const base = tenantWorkspacePath(context.tenant.slug, workspace, "students");
  const detailHref = (student: Student) => `${base}/${encodeURIComponent(student.public_id)}`;

  let content: ReactNode;

  if (students.isPending) {
    content = <LoadingState message={t("students.loading")} />;
  } else if (students.isError || !students.data) {
    const message = getLoadErrorMessage(students.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void students.refetch()}
      />
    );
  } else if (students.data.students.length === 0) {
    const filtered = filters.search !== "" || filters.status !== "all";
    content = (
      <EmptyState
        title={filtered ? t("students.empty.filteredTitle") : t("students.empty.title")}
        description={
          filtered
            ? t("students.empty.filteredDescription")
            : canAdminister
              ? t("students.empty.description")
              : t("students.empty.tutorDescription")
        }
      />
    );
  } else {
    content = (
      <div aria-busy={students.isFetching} className="space-y-2">
        <ul className="space-y-3 md:hidden" aria-label={t("students.listLabel")}>
          {students.data.students.map((student) => (
            <li key={student.public_id}>
              <Link
                href={detailHref(student)}
                className="block space-y-1 rounded-lg border p-3 outline-none hover:bg-muted/50 focus-visible:ring-3 focus-visible:ring-ring/50"
              >
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0">
                    <p className="truncate font-medium">{student.name}</p>
                    <p className="font-mono text-xs text-muted-foreground">
                      {student.student_code}
                    </p>
                  </div>
                  <RecordStatusBadge status={student.status} />
                </div>
                <p className="text-xs text-muted-foreground">
                  {t("students.activeClasses", { count: student.active_class_count })}
                </p>
              </Link>
            </li>
          ))}
        </ul>
        <div className="hidden md:block">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>{t("students.fields.code")}</TableHead>
                <TableHead>{t("students.fields.name")}</TableHead>
                <TableHead>{t("students.fields.academicLevel")}</TableHead>
                <TableHead>{t("students.fields.classes")}</TableHead>
                <TableHead>{t("students.fields.status")}</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {students.data.students.map((student) => (
                <TableRow key={student.public_id}>
                  <TableCell className="font-mono text-sm">{student.student_code}</TableCell>
                  <TableCell>
                    <Link
                      href={detailHref(student)}
                      className="font-medium underline-offset-4 outline-none hover:underline focus-visible:ring-3 focus-visible:ring-ring/50"
                    >
                      {student.name}
                    </Link>
                    {student.email && (
                      <p className="text-sm text-muted-foreground">{student.email}</p>
                    )}
                  </TableCell>
                  <TableCell>{student.academic_level ?? "—"}</TableCell>
                  <TableCell>{student.active_class_count}</TableCell>
                  <TableCell>
                    <RecordStatusBadge status={student.status} />
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
        <DataPagination
          pagination={students.data.pagination}
          disabled={students.isFetching}
          onPageChange={(page) => setFilters((current) => ({ ...current, page }))}
        />
      </div>
    );
  }

  return (
    <PageContainer>
      <PageHeader
        title={t("students.title")}
        description={canAdminister ? t("students.subtitle") : t("students.tutorSubtitle")}
        actions={
          canAdminister ? (
            <div className="flex flex-wrap gap-2">
              <Link href={`${base}/import`} className={buttonVariants({ variant: "outline" })}>
                <FileUp aria-hidden="true" />
                {t("students.import.open")}
              </Link>
              <RegisterStudentDialog />
            </div>
          ) : undefined
        }
      />
      <div role="search" className="grid gap-3 sm:grid-cols-[1fr_auto]">
        <div className="relative">
          <Label htmlFor="student-search" className="sr-only">
            {t("students.filters.search")}
          </Label>
          <Search
            aria-hidden="true"
            className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
          />
          <Input
            id="student-search"
            type="search"
            className="h-9 pl-8"
            maxLength={100}
            placeholder={
              canAdminister ? t("students.filters.search") : t("students.filters.searchLimited")
            }
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
          />
        </div>
        <div>
          <Label htmlFor="student-status" className="sr-only">
            {t("students.fields.status")}
          </Label>
          <NativeSelect
            id="student-status"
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
    </PageContainer>
  );
}
