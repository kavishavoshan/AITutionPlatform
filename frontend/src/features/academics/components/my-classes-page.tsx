"use client";

import type { ReactNode } from "react";

import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import {
  EnrollmentStatusBadge,
  useFormatDate,
} from "@/features/academics/components/academic-badges";
import { useMyClasses } from "@/hooks/academics/use-academics";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { useLocale } from "@/providers/locale-provider";

/**
 * The signed-in student's own classes. Shows only data the backend returns
 * for the student: class details and the tutor's name, never classmates.
 */
export function MyClassesPage() {
  const { t } = useLocale();
  const date = useFormatDate();
  const classes = useMyClasses();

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
  } else if (classes.data.enrollments.length === 0) {
    content = (
      <EmptyState
        title={t("myClasses.empty.title")}
        description={t("myClasses.empty.description")}
      />
    );
  } else {
    content = (
      <ul className="grid gap-4 sm:grid-cols-2" aria-label={t("myClasses.title")}>
        {classes.data.enrollments.map((enrollment) => (
          <li key={`${enrollment.class.public_id}-${enrollment.enrolled_at}`}>
            <Card className="h-full">
              <CardHeader>
                <CardTitle className="flex items-start justify-between gap-2">
                  <h2 className="text-base font-semibold">{enrollment.class.name}</h2>
                  <EnrollmentStatusBadge status={enrollment.status} />
                </CardTitle>
              </CardHeader>
              <CardContent>
                <dl className="grid gap-2 text-sm">
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">{t("classes.fields.subject")}:</dt>
                    <dd>{enrollment.class.subject.name}</dd>
                  </div>
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">{t("classes.fields.academicYear")}:</dt>
                    <dd>{enrollment.class.academic_year}</dd>
                  </div>
                  {enrollment.class.grade_level && (
                    <div className="flex gap-2">
                      <dt className="text-muted-foreground">{t("classes.fields.gradeLevel")}:</dt>
                      <dd>{enrollment.class.grade_level}</dd>
                    </div>
                  )}
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">{t("classes.fields.tutor")}:</dt>
                    <dd>{enrollment.class.tutor?.name ?? t("classes.noTutor")}</dd>
                  </div>
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">{t("myClasses.enrolled")}:</dt>
                    <dd>
                      {date(enrollment.enrolled_at)}
                      {enrollment.ended_at && ` – ${date(enrollment.ended_at)}`}
                    </dd>
                  </div>
                </dl>
              </CardContent>
            </Card>
          </li>
        ))}
      </ul>
    );
  }

  return (
    <PageContainer>
      <PageHeader
        title={t("myClasses.title")}
        description={
          classes.data
            ? t("myClasses.subtitle", {
                name: classes.data.student.name ?? "",
                code: classes.data.student.student_code,
              })
            : undefined
        }
      />
      {content}
    </PageContainer>
  );
}
