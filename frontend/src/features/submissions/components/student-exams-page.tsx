"use client";

import Link from "next/link";
import { useState, type ReactNode } from "react";
import { Search } from "lucide-react";

import { DataPagination } from "@/components/common/pagination/data-pagination";
import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { NativeSelect } from "@/components/forms/native-select";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import { useFormatInstant } from "@/features/exams/components/exam-badges";
import {
  AvailabilityBadge,
  SubmissionStatusBadge,
} from "@/features/submissions/components/submission-shared";
import { useDebouncedSearch } from "@/hooks/academics/use-debounced-search";
import { useMyExams } from "@/hooks/submissions/use-submissions";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import type { StudentExamFilters } from "@/types/submissions";

const AVAILABILITY = ["upcoming", "open", "closed"] as const;

/** /student/examinations: the student's own examinations (AIT-026). */
export function StudentExamsPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const formatInstant = useFormatInstant();
  const [filters, setFilters] = useState<StudentExamFilters>({
    search: "",
    availability: "all",
    page: 1,
  });
  const [searchInput, setSearchInput] = useDebouncedSearch(setFilters);
  const exams = useMyExams(filters);

  if (!context) return null;

  const base = tenantWorkspacePath(context.tenant.slug, "student", "examinations");
  let content: ReactNode;

  if (exams.isPending) {
    content = <LoadingState message={t("studentExams.loading")} />;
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
      <EmptyState
        title={t("studentExams.empty.title")}
        description={t("studentExams.empty.description")}
      />
    );
  } else {
    content = (
      <div aria-busy={exams.isFetching} className="space-y-3">
        <ul className="grid gap-3 md:grid-cols-2" aria-label={t("studentExams.title")}>
          {exams.data.exams.map((exam) => (
            <li key={exam.public_id}>
              <Link
                href={`${base}/${encodeURIComponent(exam.public_id)}`}
                className="block h-full space-y-2 rounded-lg border p-4 hover:bg-muted/50 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
              >
                <div className="flex items-start justify-between gap-2">
                  <p className="font-medium">{exam.title}</p>
                  <AvailabilityBadge availability={exam.availability} />
                </div>
                <p className="text-sm text-muted-foreground">
                  {exam.class.subject.name} · {exam.class.name}
                  {exam.class.tutor?.name ? ` · ${exam.class.tutor.name}` : ""}
                </p>
                <dl className="grid grid-cols-2 gap-1 text-xs">
                  <dt className="text-muted-foreground">{t("studentExams.fields.opens")}</dt>
                  <dd>{formatInstant(exam.opens_at, exam.timezone)}</dd>
                  <dt className="text-muted-foreground">{t("studentExams.fields.deadline")}</dt>
                  <dd>{formatInstant(exam.effective_close_at, exam.timezone)}</dd>
                  <dt className="text-muted-foreground">{t("studentExams.fields.marks")}</dt>
                  <dd>{exam.maximum_marks ?? "—"}</dd>
                </dl>
                <SubmissionStatusBadge status={exam.my_submission?.state ?? "not_started"} />
              </Link>
            </li>
          ))}
        </ul>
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
      <PageHeader title={t("studentExams.title")} description={t("studentExams.subtitle")} />
      <div role="search" className="grid gap-3 sm:grid-cols-[1fr_auto]">
        <div className="relative">
          <Label htmlFor="my-exam-search" className="sr-only">
            {t("studentExams.search")}
          </Label>
          <Search
            aria-hidden="true"
            className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
          />
          <Input
            id="my-exam-search"
            type="search"
            className="h-9 pl-8"
            maxLength={100}
            placeholder={t("studentExams.search")}
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
          />
        </div>
        <div>
          <Label htmlFor="my-exam-availability" className="sr-only">
            {t("studentExams.fields.availability")}
          </Label>
          <NativeSelect
            id="my-exam-availability"
            value={filters.availability}
            onChange={(event) => {
              const availability =
                AVAILABILITY.find((item) => item === event.target.value) ?? "all";
              setFilters((current) => ({ ...current, availability, page: 1 }));
            }}
          >
            <option value="all">{t("studentExams.availability.all")}</option>
            {AVAILABILITY.map((item) => (
              <option key={item} value={item}>
                {t(`studentExams.availability.${item}`)}
              </option>
            ))}
          </NativeSelect>
        </div>
      </div>
      {content}
    </PageContainer>
  );
}
