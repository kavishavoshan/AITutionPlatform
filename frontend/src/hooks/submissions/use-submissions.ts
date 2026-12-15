"use client";

import { keepPreviousData, useQuery, useQueryClient } from "@tanstack/react-query";

import { academicKey, useAcademicScope } from "@/hooks/academics/use-academics";
import { useTenantMutation } from "@/hooks/tenant-admin/use-tenant-mutation";
import { queryKeys } from "@/lib/query-keys";
import {
  allowResubmission,
  discardSubmission,
  finalizeSubmission,
  getExamSubmission,
  getMyExam,
  getMySubmission,
  listExamSubmissions,
  listMyExams,
  listMySubmissions,
  removeAnswerFile,
  reorderAnswerFiles,
  startSubmission,
  uploadAnswerFile,
} from "@/services/tenant/submissions-service";
import type { RosterFilters, StudentExamFilters, Submission } from "@/types/submissions";

const PAGE_SIZE = 20;

const RESOURCES = {
  myExams: "my-exams",
  mySubmissions: "my-submissions",
  staff: "exam-submissions",
} as const;

/*
 * Query keys are scoped by tenant and signed-in user (academicKey), and
 * mutations are bound to the tenant and session they started in
 * (useTenantMutation), so a late upload response can never update another
 * workspace, tenant or user. Answer papers are never cached as data: files
 * are fetched as in-memory Blobs on demand.
 */

function useInvalidate() {
  const client = useQueryClient();
  return (tenantPublicId: string, ...resources: string[]) => {
    for (const resource of resources) {
      void client.invalidateQueries({
        queryKey: queryKeys.tenantResource(tenantPublicId, resource),
      });
    }
  };
}

export function useMyExams(filters: StudentExamFilters) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCES.myExams, "list", { ...filters }),
    queryFn: ({ signal }) => listMyExams(scope.slug, filters, PAGE_SIZE, signal),
    enabled: scope.slug !== "",
    placeholderData: keepPreviousData,
  });
}

export function useMyExam(examId: string) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCES.myExams, "detail", examId),
    queryFn: ({ signal }) => getMyExam(scope.slug, examId, signal),
    enabled: scope.slug !== "" && examId !== "",
  });
}

export function useMySubmissions(page: number) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCES.mySubmissions, "list", page),
    queryFn: ({ signal }) => listMySubmissions(scope.slug, page, PAGE_SIZE, signal),
    enabled: scope.slug !== "",
    placeholderData: keepPreviousData,
  });
}

/** Polls while files are being checked; stops when none is or the page is left. */
export function useMySubmission(submissionId: string) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCES.mySubmissions, "detail", submissionId),
    queryFn: ({ signal }) => getMySubmission(scope.slug, submissionId, signal),
    enabled: scope.slug !== "" && submissionId !== "",
    refetchInterval: (query) =>
      query.state.data?.files.some((file) => file.status === "pending") ? 3000 : false,
  });
}

function useApplySubmission() {
  const client = useQueryClient();
  const { userId } = useAcademicScope();
  const invalidate = useInvalidate();

  return (submission: Submission, tenantPublicId: string) => {
    client.setQueryData(
      academicKey(
        { publicId: tenantPublicId, userId },
        RESOURCES.mySubmissions,
        "detail",
        submission.public_id,
      ),
      submission,
    );
    invalidate(tenantPublicId, RESOURCES.myExams, RESOURCES.mySubmissions);
  };
}

export function useStartSubmission(examId: string) {
  const apply = useApplySubmission();
  return useTenantMutation<Submission, void>({
    mutationFn: (tenant) => startSubmission(tenant.slug, examId),
    onCurrentSuccess: (submission, scope) => apply(submission, scope.tenantPublicId),
  });
}

export function useUploadAnswer(submissionId: string) {
  const apply = useApplySubmission();
  return useTenantMutation<Submission, { file: File; onProgress?: (percent: number) => void }>({
    mutationFn: (tenant, { file, onProgress }) =>
      uploadAnswerFile(tenant.slug, submissionId, file, onProgress),
    onCurrentSuccess: (submission, scope) => apply(submission, scope.tenantPublicId),
    // The variables hold the File: do not keep them after the request.
    gcTime: 0,
  });
}

export function useRemoveAnswer(submissionId: string) {
  const apply = useApplySubmission();
  return useTenantMutation<Submission, string>({
    mutationFn: (tenant, fileId) => removeAnswerFile(tenant.slug, submissionId, fileId),
    onCurrentSuccess: (submission, scope) => apply(submission, scope.tenantPublicId),
  });
}

export function useReorderAnswers(submissionId: string) {
  const apply = useApplySubmission();
  return useTenantMutation<Submission, { files: string[]; lockVersion: number }>({
    mutationFn: (tenant, { files, lockVersion }) =>
      reorderAnswerFiles(tenant.slug, submissionId, files, lockVersion),
    onCurrentSuccess: (submission, scope) => apply(submission, scope.tenantPublicId),
  });
}

export function useFinalizeSubmission(submissionId: string) {
  const apply = useApplySubmission();
  return useTenantMutation<Submission, number>({
    mutationFn: (tenant, lockVersion) => finalizeSubmission(tenant.slug, submissionId, lockVersion),
    onCurrentSuccess: (submission, scope) => apply(submission, scope.tenantPublicId),
  });
}

export function useDiscardSubmission(submissionId: string) {
  const invalidate = useInvalidate();
  return useTenantMutation<void, void>({
    mutationFn: (tenant) => discardSubmission(tenant.slug, submissionId),
    onCurrentSuccess: (_result, scope) =>
      invalidate(scope.tenantPublicId, RESOURCES.myExams, RESOURCES.mySubmissions),
  });
}

/* Staff ---------------------------------------------------------------- */

export function useExamSubmissions(examId: string, filters: RosterFilters) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCES.staff, "list", { examId, ...filters }),
    queryFn: ({ signal }) => listExamSubmissions(scope.slug, examId, filters, PAGE_SIZE, signal),
    enabled: scope.slug !== "" && examId !== "",
    placeholderData: keepPreviousData,
  });
}

export function useExamSubmission(examId: string, submissionId: string) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCES.staff, "detail", { examId, submissionId }),
    queryFn: ({ signal }) => getExamSubmission(scope.slug, examId, submissionId, signal),
    enabled: scope.slug !== "" && examId !== "" && submissionId !== "",
  });
}

export function useAllowResubmission(examId: string) {
  const invalidate = useInvalidate();
  return useTenantMutation<{ attempts_allowed: number }, string>({
    mutationFn: (tenant, studentId) => allowResubmission(tenant.slug, examId, studentId),
    onCurrentSuccess: (_result, scope) => invalidate(scope.tenantPublicId, RESOURCES.staff),
  });
}
