"use client";

import Link from "next/link";
import { useState, type ReactNode } from "react";

import { DataPagination } from "@/components/common/pagination/data-pagination";
import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import { useFormatInstant } from "@/features/exams/components/exam-badges";
import { SubmissionStatusBadge } from "@/features/submissions/components/submission-shared";
import { useMySubmissions } from "@/hooks/submissions/use-submissions";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";

/** /student/submissions: the student's submission history (AIT-027). */
export function StudentSubmissionsPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const formatInstant = useFormatInstant();
  const [page, setPage] = useState(1);
  const history = useMySubmissions(page);

  if (!context) return null;

  const base = tenantWorkspacePath(context.tenant.slug, "student", "submissions");
  // History times are shown in the device time zone (no tenant zone in the list).
  const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;
  let content: ReactNode;

  if (history.isPending) {
    content = <LoadingState message={t("submissions.loading")} />;
  } else if (history.isError || !history.data) {
    const message = getLoadErrorMessage(history.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void history.refetch()}
      />
    );
  } else if (history.data.submissions.length === 0) {
    content = (
      <EmptyState
        title={t("submissions.empty.title")}
        description={t("submissions.empty.description")}
      />
    );
  } else {
    content = (
      <div aria-busy={history.isFetching} className="space-y-3">
        <ul className="divide-y rounded-lg border">
          {history.data.submissions.map((item) => (
            <li key={item.public_id}>
              <Link
                href={`${base}/${encodeURIComponent(item.public_id)}`}
                className="flex flex-wrap items-center justify-between gap-2 p-3 hover:bg-muted/50 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
              >
                <span className="min-w-0">
                  <span className="block font-medium">{item.exam.title}</span>
                  <span className="text-xs text-muted-foreground">
                    {t("submissions.attempt", { attempt: item.attempt_no })}
                    {item.submitted_at && ` · ${formatInstant(item.submitted_at, timezone)}`}
                  </span>
                </span>
                <SubmissionStatusBadge status={item.status} />
              </Link>
            </li>
          ))}
        </ul>
        <DataPagination
          pagination={history.data.pagination}
          disabled={history.isFetching}
          onPageChange={setPage}
        />
      </div>
    );
  }

  return (
    <PageContainer>
      <PageHeader title={t("submissions.title")} description={t("submissions.subtitle")} />
      {content}
    </PageContainer>
  );
}
