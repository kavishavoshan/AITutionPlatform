"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useState, type ReactNode } from "react";
import { Search } from "lucide-react";

import { DataPagination } from "@/components/common/pagination/data-pagination";
import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { NativeSelect } from "@/components/forms/native-select";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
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
  useActiveTenant,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import { TenantModulePage } from "@/features/workspaces/components/tenant-pages";
import { CreateExamDialog } from "@/features/exams/components/create-exam-dialog";
import { ExamStatusBadge, useFormatInstant } from "@/features/exams/components/exam-badges";
import { useDebouncedSearch } from "@/hooks/academics/use-debounced-search";
import { useExams } from "@/hooks/exams/use-exams";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { isTenantWorkspace, tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import type { ExamListFilters } from "@/types/exams";

const STATUSES = ["draft", "ready", "published", "closed", "archived"] as const;

/**
 * /examinations: staff management list. Students keep the placeholder until
 * student examinations are delivered (AIT-026).
 */
export function ExaminationsRoute() {
  const params = useParams<{ workspace: string }>();

  return params.workspace === "student" ? (
    <TenantModulePage moduleSlug="examinations" />
  ) : (
    <ExamsPage />
  );
}

export function ExamsPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const canManage = useTenantPermission("examinations.manage");
  const formatInstant = useFormatInstant();
  const [filters, setFilters] = useState<ExamListFilters>({ search: "", status: "all", page: 1 });
  const [searchInput, setSearchInput] = useDebouncedSearch(setFilters);
  const exams = useExams(filters);

  if (!context) return null;

  const base = tenantWorkspacePath(context.tenant.slug, workspace, "examinations");
  const detailHref = (id: string) => `${base}/${encodeURIComponent(id)}`;
  let content: ReactNode;

  if (exams.isPending) {
    content = <LoadingState message={t("exams.loading")} />;
  } else if (exams.isError || !exams.data) {
    const message = getLoadErrorMessage(exams.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void exams.refetch()}
      />
    );
  } else if (exams.data.exams.length === 0) {
    content = (
      <EmptyState title={t("exams.empty.title")} description={t("exams.empty.description")} />
    );
  } else {
    content = (
      <div aria-busy={exams.isFetching} className="space-y-2">
        <ul className="space-y-3 md:hidden" aria-label={t("exams.title")}>
          {exams.data.exams.map((exam) => (
            <li key={exam.public_id}>
              <Link
                href={detailHref(exam.public_id)}
                className="block space-y-1 rounded-lg border p-3 hover:bg-muted/50"
              >
                <div className="flex items-start justify-between gap-2">
                  <p className="font-medium">{exam.title}</p>
                  <ExamStatusBadge status={exam.status} />
                </div>
                <p className="text-xs text-muted-foreground">
                  {exam.class.name} · {t("exams.marksValue", { marks: exam.maximum_marks ?? "—" })}
                </p>
              </Link>
            </li>
          ))}
        </ul>
        <div className="hidden md:block">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>{t("exams.fields.title")}</TableHead>
                <TableHead>{t("exams.fields.class")}</TableHead>
                <TableHead>{t("exams.fields.maximumMarks")}</TableHead>
                <TableHead>{t("exams.fields.opensAt")}</TableHead>
                <TableHead>{t("exams.fields.status")}</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {exams.data.exams.map((exam) => (
                <TableRow key={exam.public_id}>
                  <TableCell>
                    <Link
                      href={detailHref(exam.public_id)}
                      className="font-medium underline-offset-4 hover:underline"
                    >
                      {exam.title}
                    </Link>
                  </TableCell>
                  <TableCell>{exam.class.name}</TableCell>
                  <TableCell>{exam.maximum_marks ?? "—"}</TableCell>
                  <TableCell>{formatInstant(exam.opens_at, exam.timezone)}</TableCell>
                  <TableCell>
                    <ExamStatusBadge status={exam.status} />
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
        <DataPagination
          pagination={exams.data.pagination}
          disabled={exams.isFetching}
          onPageChange={(page) => setFilters((current) => ({ ...current, page }))}
        />
      </div>
    );
  }

  return (
    <PageContainer>
      <PageHeader
        title={t("exams.title")}
        description={t("exams.subtitle")}
        actions={canManage ? <CreateExamDialog detailHref={detailHref} /> : undefined}
      />
      <div role="search" className="grid gap-3 sm:grid-cols-[1fr_auto]">
        <div className="relative">
          <Label htmlFor="exam-search" className="sr-only">
            {t("exams.search")}
          </Label>
          <Search
            aria-hidden="true"
            className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
          />
          <Input
            id="exam-search"
            type="search"
            className="h-9 pl-8"
            maxLength={100}
            placeholder={t("exams.search")}
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
          />
        </div>
        <div>
          <Label htmlFor="exam-status" className="sr-only">
            {t("exams.fields.status")}
          </Label>
          <NativeSelect
            id="exam-status"
            value={filters.status}
            onChange={(event) => {
              const value = event.target.value;
              const status = STATUSES.find((item) => item === value) ?? "all";
              setFilters((current) => ({ ...current, status, page: 1 }));
            }}
          >
            <option value="all">{t("academics.filters.allStatuses")}</option>
            {STATUSES.map((status) => (
              <option key={status} value={status}>
                {t(`exams.status.${status}`)}
              </option>
            ))}
          </NativeSelect>
        </div>
      </div>
      {content}
    </PageContainer>
  );
}
