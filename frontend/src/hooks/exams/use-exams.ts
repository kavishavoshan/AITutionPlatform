"use client";

import { keepPreviousData, useQuery, useQueryClient } from "@tanstack/react-query";

import { academicKey, useAcademicScope } from "@/hooks/academics/use-academics";
import { useTenantMutation } from "@/hooks/tenant-admin/use-tenant-mutation";
import { queryKeys } from "@/lib/query-keys";
import {
  approveScheme,
  createExam,
  createScheme,
  discardScheme,
  getExam,
  getScheme,
  listExams,
  listExtractions,
  listSchemes,
  removeExamFile,
  requestExtraction,
  saveQuestions,
  saveScheme,
  transitionExam,
  updateExam,
  updateExamVersion,
  uploadExamFile,
} from "@/services/tenant/exams-service";
import type {
  AnswerDraft,
  CreateExamInput,
  ExamDetail,
  ExamDetailsFormValues,
  ExamFile,
  ExamListFilters,
  ExamTransition,
  Extraction,
  FilePurpose,
  QuestionsInput,
  SchemeDetail,
} from "@/types/exams";

export const EXAM_PAGE_SIZE = 20;

/*
 * Query keys are scoped by tenant and signed-in user (academicKey). Every
 * mutation is bound to the tenant it started in (useTenantMutation), so a
 * late response cannot update another tenant's or user's workspace.
 * Marking scheme saves carry lock_version; a stale editor gets a conflict
 * instead of overwriting newer content.
 */

const RESOURCES = {
  exams: "exams",
  schemes: "marking-schemes",
  extractions: "rubric-extractions",
} as const;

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

export function useExams(filters: ExamListFilters) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCES.exams, "list", { ...filters }),
    queryFn: ({ signal }) => listExams(scope.slug, filters, EXAM_PAGE_SIZE, signal),
    enabled: scope.slug !== "",
    placeholderData: keepPreviousData,
    staleTime: 15_000,
  });
}

export function useExam(examPublicId: string) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCES.exams, "detail", examPublicId),
    queryFn: ({ signal }) => getExam(scope.slug, examPublicId, signal),
    enabled: scope.slug !== "" && examPublicId !== "",
    // Files are inspected and scanned in the background: refresh while any is
    // pending. Polling stops when the page unmounts or nothing is pending.
    refetchInterval: (query) =>
      query.state.data?.current_version.files.some((file) => file.status === "pending")
        ? 3000
        : false,
  });
}

function useApplyExam() {
  const client = useQueryClient();
  const invalidate = useInvalidate();
  const { userId } = useAcademicScope();

  return (exam: ExamDetail, tenantPublicId: string) => {
    client.setQueryData(
      academicKey({ publicId: tenantPublicId, userId }, RESOURCES.exams, "detail", exam.public_id),
      exam,
    );
    invalidate(tenantPublicId, RESOURCES.exams, RESOURCES.schemes);
  };
}

export function useCreateExam() {
  const apply = useApplyExam();
  return useTenantMutation<ExamDetail, CreateExamInput>({
    mutationFn: (tenant, input) => createExam(tenant.slug, input),
    onCurrentSuccess: (exam, scope) => apply(exam, scope.tenantPublicId),
  });
}

export function useUpdateExam(examPublicId: string) {
  const apply = useApplyExam();
  return useTenantMutation<ExamDetail, ExamDetailsFormValues>({
    mutationFn: (tenant, input) => updateExam(tenant.slug, examPublicId, input),
    onCurrentSuccess: (exam, scope) => apply(exam, scope.tenantPublicId),
  });
}

export function useUpdateExamVersion(examPublicId: string) {
  const apply = useApplyExam();
  return useTenantMutation<ExamDetail, { maximum_marks: string; instructions: string }>({
    mutationFn: (tenant, input) => updateExamVersion(tenant.slug, examPublicId, input),
    onCurrentSuccess: (exam, scope) => apply(exam, scope.tenantPublicId),
  });
}

export function useSaveQuestions(examPublicId: string) {
  const apply = useApplyExam();
  return useTenantMutation<ExamDetail, QuestionsInput>({
    mutationFn: (tenant, input) => saveQuestions(tenant.slug, examPublicId, input),
    onCurrentSuccess: (exam, scope) => apply(exam, scope.tenantPublicId),
  });
}

export function useExamTransition(examPublicId: string) {
  const apply = useApplyExam();
  return useTenantMutation<ExamDetail, ExamTransition>({
    mutationFn: (tenant, transition) => transitionExam(tenant.slug, examPublicId, transition),
    onCurrentSuccess: (exam, scope) => apply(exam, scope.tenantPublicId),
  });
}

export function useUploadExamFile(examPublicId: string) {
  const invalidate = useInvalidate();
  return useTenantMutation<
    ExamFile,
    { purpose: FilePurpose; file: File; onProgress?: (percent: number) => void }
  >({
    mutationFn: (tenant, { purpose, file, onProgress }) =>
      uploadExamFile(tenant.slug, examPublicId, purpose, file, onProgress),
    onCurrentSuccess: (_file, scope) => invalidate(scope.tenantPublicId, RESOURCES.exams),
  });
}

export function useRemoveExamFile(examPublicId: string) {
  const invalidate = useInvalidate();
  return useTenantMutation<void, string>({
    mutationFn: (tenant, filePublicId) => removeExamFile(tenant.slug, examPublicId, filePublicId),
    onCurrentSuccess: (_result, scope) => invalidate(scope.tenantPublicId, RESOURCES.exams),
  });
}

export function useSchemes(examPublicId: string) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCES.schemes, "list", examPublicId),
    queryFn: ({ signal }) => listSchemes(scope.slug, examPublicId, signal),
    enabled: scope.slug !== "" && examPublicId !== "",
  });
}

export function useScheme(examPublicId: string, schemePublicId: string) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCES.schemes, "detail", `${examPublicId}:${schemePublicId}`),
    queryFn: ({ signal }) => getScheme(scope.slug, examPublicId, schemePublicId, signal),
    enabled: scope.slug !== "" && examPublicId !== "" && schemePublicId !== "",
  });
}

function useApplyScheme(examPublicId: string) {
  const client = useQueryClient();
  const invalidate = useInvalidate();
  const { userId } = useAcademicScope();

  return (scheme: SchemeDetail, tenantPublicId: string) => {
    client.setQueryData(
      academicKey(
        { publicId: tenantPublicId, userId },
        RESOURCES.schemes,
        "detail",
        `${examPublicId}:${scheme.public_id}`,
      ),
      scheme,
    );
    invalidate(tenantPublicId, RESOURCES.schemes, RESOURCES.exams);
  };
}

export function useCreateScheme(examPublicId: string) {
  const apply = useApplyScheme(examPublicId);
  return useTenantMutation<SchemeDetail, string | null>({
    mutationFn: (tenant, basedOn) => createScheme(tenant.slug, examPublicId, basedOn),
    onCurrentSuccess: (scheme, scope) => apply(scheme, scope.tenantPublicId),
  });
}

export function useSaveScheme(examPublicId: string, schemePublicId: string) {
  const apply = useApplyScheme(examPublicId);
  return useTenantMutation<SchemeDetail, { lockVersion: number; answers: AnswerDraft[] }>({
    mutationFn: (tenant, { lockVersion, answers }) =>
      saveScheme(tenant.slug, examPublicId, schemePublicId, lockVersion, answers),
    onCurrentSuccess: (scheme, scope) => apply(scheme, scope.tenantPublicId),
  });
}

export function useApproveScheme(examPublicId: string, schemePublicId: string) {
  const apply = useApplyScheme(examPublicId);
  return useTenantMutation<SchemeDetail, number>({
    mutationFn: (tenant, lockVersion) =>
      approveScheme(tenant.slug, examPublicId, schemePublicId, lockVersion),
    onCurrentSuccess: (scheme, scope) => apply(scheme, scope.tenantPublicId),
  });
}

export function useDiscardScheme(examPublicId: string) {
  const invalidate = useInvalidate();
  return useTenantMutation<void, string>({
    mutationFn: (tenant, schemePublicId) =>
      discardScheme(tenant.slug, examPublicId, schemePublicId),
    onCurrentSuccess: (_result, scope) =>
      invalidate(scope.tenantPublicId, RESOURCES.schemes, RESOURCES.exams),
  });
}

/** Polls while an extraction is pending or running. */
export function useExtractions(examPublicId: string) {
  const scope = useAcademicScope();
  return useQuery({
    queryKey: academicKey(scope, RESOURCES.extractions, "list", examPublicId),
    queryFn: ({ signal }) => listExtractions(scope.slug, examPublicId, signal),
    enabled: scope.slug !== "" && examPublicId !== "",
    refetchInterval: (query) =>
      query.state.data?.some((item) => item.status === "pending" || item.status === "running")
        ? 3000
        : false,
  });
}

export function useRequestExtraction(examPublicId: string) {
  const invalidate = useInvalidate();
  return useTenantMutation<Extraction, void>({
    mutationFn: (tenant) => requestExtraction(tenant.slug, examPublicId),
    onCurrentSuccess: (_extraction, scope) =>
      invalidate(scope.tenantPublicId, RESOURCES.extractions, RESOURCES.schemes, RESOURCES.exams),
  });
}
