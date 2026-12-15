"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useState, type ReactNode } from "react";
import { ArrowLeft, Search } from "lucide-react";
import { toast } from "sonner";

import { DataPagination } from "@/components/common/pagination/data-pagination";
import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { PageNotFoundState } from "@/features/auth/components/auth-states";
import { ConfirmDialog } from "@/components/forms/confirm-dialog";
import { NativeSelect } from "@/components/forms/native-select";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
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
import { useFormatInstant } from "@/features/exams/components/exam-badges";
import { SubmissionStatusBadge } from "@/features/submissions/components/submission-shared";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { useDebouncedSearch } from "@/hooks/academics/use-debounced-search";
import { useAllowResubmission, useExamSubmissions } from "@/hooks/submissions/use-submissions";
import { ApiError } from "@/lib/api/api-error";
import { publicIdSchema } from "@/lib/auth/schemas";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { isTenantWorkspace, tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import type { RosterFilters, RosterRow } from "@/types/submissions";

const STATUSES = ["submitted", "outstanding", "in_progress"] as const;

/** /[workspace]/examinations/[examId]/submissions: staff monitoring (AIT-027). */
export function StaffSubmissionsPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string; examId: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const formatInstant = useFormatInstant();
  const canManage = useTenantPermission("examinations.manage");
  const valid = publicIdSchema.safeParse(params.examId).success && workspace !== "student";
  const [filters, setFilters] = useState<RosterFilters>({ search: "", status: "all", page: 1 });
  const [searchInput, setSearchInput] = useDebouncedSearch(setFilters);
  const [resubmitting, setResubmitting] = useState<RosterRow | null>(null);
  const roster = useExamSubmissions(valid ? params.examId : "", filters);
  const allow = useAllowResubmission(params.examId);

  if (!context) return null;

  const examHref = `${tenantWorkspacePath(context.tenant.slug, workspace, "examinations")}/${encodeURIComponent(params.examId)}`;
  const back = (
    <Link href={examHref} className={buttonVariants({ variant: "outline" })}>
      <ArrowLeft aria-hidden="true" />
      {t("staffSubmissions.back")}
    </Link>
  );

  if (!valid || (roster.error instanceof ApiError && roster.error.status === 404)) {
    return (
      <PageContainer>
        <PageNotFoundState />
        {back}
      </PageContainer>
    );
  }

  let content: ReactNode;

  if (roster.isPending) {
    content = <LoadingState message={t("staffSubmissions.loading")} />;
  } else if (roster.isError || !roster.data) {
    const message = getLoadErrorMessage(roster.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void roster.refetch()}
      />
    );
  } else if (roster.data.rows.length === 0) {
    content = (
      <EmptyState
        title={t("staffSubmissions.empty.title")}
        description={t("staffSubmissions.empty.description")}
      />
    );
  } else {
    const { rows, meta } = roster.data;
    content = (
      <div aria-busy={roster.isFetching} className="space-y-3">
        {/* Mobile: one card per student (the table would clip on narrow screens). */}
        <ul className="space-y-3 md:hidden" aria-label={t("staffSubmissions.title")}>
          {rows.map((row) => (
            <li key={row.student.public_id} className="space-y-2 rounded-lg border p-3">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                  <p className="font-medium break-words">
                    {row.student.display_name ?? row.student.student_code}
                  </p>
                  <p className="text-xs text-muted-foreground">{row.student.student_code}</p>
                </div>
                <SubmissionStatusBadge status={row.state} />
              </div>
              <p className="text-xs text-muted-foreground">
                {formatInstant(row.latest?.submitted_at ?? null, meta.exam.timezone)}
                {row.latest?.submitted_in_grace && ` · ${t("staffSubmissions.grace")}`}
                {!row.enrolled && ` · ${t("staffSubmissions.leftClass")}`}
              </p>
              <p className="text-sm">
                {row.latest
                  ? t("staffSubmissions.filesPages", {
                      files: row.latest.file_count,
                      pages: row.latest.page_count ?? "—",
                    })
                  : row.draft_files
                    ? t("staffSubmissions.draftFiles", row.draft_files)
                    : "—"}
              </p>
              <div className="flex flex-wrap gap-2">
                {row.latest && (
                  <Link
                    href={`${examHref}/submissions/${encodeURIComponent(row.latest.public_id)}`}
                    className={buttonVariants({ variant: "outline", size: "sm" })}
                  >
                    {t("staffSubmissions.view")}
                  </Link>
                )}
                {canManage &&
                  row.latest &&
                  row.attempts_used >= row.attempts_allowed &&
                  meta.exam.availability === "open" && (
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      onClick={() => setResubmitting(row)}
                    >
                      {t("staffSubmissions.allowResubmission")}
                    </Button>
                  )}
              </div>
            </li>
          ))}
        </ul>
        <div className="hidden md:block">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>{t("staffSubmissions.fields.student")}</TableHead>
                <TableHead>{t("staffSubmissions.fields.status")}</TableHead>
                <TableHead>{t("staffSubmissions.fields.submittedAt")}</TableHead>
                <TableHead>{t("staffSubmissions.fields.files")}</TableHead>
                <TableHead>
                  <span className="sr-only">{t("staffSubmissions.fields.actions")}</span>
                </TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((row) => (
                <TableRow key={row.student.public_id}>
                  <TableCell>
                    <span className="block font-medium">
                      {row.student.display_name ?? row.student.student_code}
                    </span>
                    <span className="text-xs text-muted-foreground">
                      {row.student.student_code}
                    </span>
                    {!row.enrolled && (
                      <Badge variant="outline" className="ml-2">
                        {t("staffSubmissions.leftClass")}
                      </Badge>
                    )}
                  </TableCell>
                  <TableCell>
                    <SubmissionStatusBadge status={row.state} />
                    {row.latest?.submitted_in_grace && (
                      <span className="ml-2 text-xs text-muted-foreground">
                        {t("staffSubmissions.grace")}
                      </span>
                    )}
                  </TableCell>
                  <TableCell>
                    {formatInstant(row.latest?.submitted_at ?? null, meta.exam.timezone)}
                  </TableCell>
                  <TableCell className="text-sm">
                    {row.latest
                      ? t("staffSubmissions.filesPages", {
                          files: row.latest.file_count,
                          pages: row.latest.page_count ?? "—",
                        })
                      : row.draft_files
                        ? t("staffSubmissions.draftFiles", row.draft_files)
                        : "—"}
                  </TableCell>
                  <TableCell className="text-right">
                    <div className="flex justify-end gap-1">
                      {row.latest && (
                        <Link
                          href={`${examHref}/submissions/${encodeURIComponent(row.latest.public_id)}`}
                          className={buttonVariants({ variant: "ghost", size: "sm" })}
                        >
                          {t("staffSubmissions.view")}
                        </Link>
                      )}
                      {canManage &&
                        row.latest &&
                        row.attempts_used >= row.attempts_allowed &&
                        meta.exam.availability === "open" && (
                          <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() => setResubmitting(row)}
                          >
                            {t("staffSubmissions.allowResubmission")}
                          </Button>
                        )}
                    </div>
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
        <DataPagination
          pagination={roster.data.pagination}
          disabled={roster.isFetching}
          onPageChange={(page) => setFilters((current) => ({ ...current, page }))}
        />
      </div>
    );
  }

  const counts = roster.data?.meta.counts;

  return (
    <PageContainer>
      <PageHeader
        title={t("staffSubmissions.title")}
        description={roster.data?.meta.exam.title ?? ""}
        actions={back}
      />
      {counts && (
        <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
          {(["enrolled", "submitted", "outstanding", "in_progress"] as const).map((key) => (
            <div key={key} className="rounded-lg border p-3">
              <dt className="text-xs text-muted-foreground">
                {t(`staffSubmissions.counts.${key}`)}
              </dt>
              <dd className="text-2xl font-semibold tabular-nums">{counts[key]}</dd>
            </div>
          ))}
        </dl>
      )}
      <div role="search" className="grid gap-3 sm:grid-cols-[1fr_auto]">
        <div className="relative">
          <Label htmlFor="roster-search" className="sr-only">
            {t("staffSubmissions.search")}
          </Label>
          <Search
            aria-hidden="true"
            className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
          />
          <Input
            id="roster-search"
            type="search"
            className="h-9 pl-8"
            maxLength={100}
            placeholder={t("staffSubmissions.search")}
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
          />
        </div>
        <div>
          <Label htmlFor="roster-status" className="sr-only">
            {t("staffSubmissions.fields.status")}
          </Label>
          <NativeSelect
            id="roster-status"
            value={filters.status}
            onChange={(event) => {
              const status = STATUSES.find((item) => item === event.target.value) ?? "all";
              setFilters((current) => ({ ...current, status, page: 1 }));
            }}
          >
            <option value="all">{t("staffSubmissions.filters.all")}</option>
            {STATUSES.map((status) => (
              <option key={status} value={status}>
                {t(`staffSubmissions.filters.${status}`)}
              </option>
            ))}
          </NativeSelect>
        </div>
      </div>
      {content}
      <MutationError error={allow.error} />
      <ConfirmDialog
        open={resubmitting !== null}
        onOpenChange={(next) => (!next ? setResubmitting(null) : undefined)}
        pending={allow.isPending}
        title={t("staffSubmissions.resubmitTitle")}
        description={t("staffSubmissions.resubmitDescription", {
          name: resubmitting?.student.display_name ?? resubmitting?.student.student_code ?? "",
        })}
        confirmLabel={t("staffSubmissions.allowResubmission")}
        onConfirm={() => {
          if (!resubmitting) return;
          allow.mutate(resubmitting.student.public_id, {
            onSuccess: () => {
              setResubmitting(null);
              toast.success(t("staffSubmissions.resubmitAllowed"));
            },
            onError: () => setResubmitting(null),
          });
        }}
      />
    </PageContainer>
  );
}
