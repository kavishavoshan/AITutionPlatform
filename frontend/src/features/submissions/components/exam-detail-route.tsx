"use client";

import { useParams } from "next/navigation";

import { ExamDetailPage } from "@/features/exams/components/exam-detail-page";
import { StudentExamDetailPage } from "@/features/submissions/components/student-exam-detail-page";

/** Students get the student examination view; staff the management view. */
export function ExamDetailRoute() {
  const params = useParams<{ workspace: string }>();

  return params.workspace === "student" ? <StudentExamDetailPage /> : <ExamDetailPage />;
}
