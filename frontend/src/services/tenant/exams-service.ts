import { z } from "zod";

import { apiClient } from "@/lib/api-client";
import { parseApiResponse, parsePaginatedApiResponse } from "@/lib/api/parse-response";
import {
  examDetailSchema,
  examFileSchema,
  examSummarySchema,
  extractionSchema,
  schemeDetailSchema,
  schemeSummarySchema,
} from "@/lib/exams/schemas";
import type { PaginationMeta } from "@/types/api";
import type {
  AnswerDraft,
  CreateExamInput,
  ExamDetail,
  ExamDetailsFormValues,
  ExamFile,
  ExamListFilters,
  ExamSummary,
  ExamTransition,
  Extraction,
  FilePurpose,
  QuestionsInput,
  SchemeDetail,
  SchemeSummary,
} from "@/types/exams";

function examsPath(tenantSlug: string, examPublicId?: string, suffix = "") {
  const base = `/tenants/${encodeURIComponent(tenantSlug)}/exams`;
  return examPublicId ? `${base}/${encodeURIComponent(examPublicId)}${suffix}` : base;
}

const blankToNull = (value: string) => (value.trim() === "" ? null : value.trim());

export async function listExams(
  tenantSlug: string,
  filters: ExamListFilters,
  perPage: number,
  signal?: AbortSignal,
): Promise<{ exams: ExamSummary[]; pagination: PaginationMeta }> {
  const params: Record<string, string | number> = { page: filters.page, per_page: perPage };
  if (filters.search.trim() !== "") params.search = filters.search.trim();
  if (filters.status !== "all") params.status = filters.status;

  const response = await apiClient.get<unknown>(examsPath(tenantSlug), { params, signal });
  const parsed = parsePaginatedApiResponse(response.data, examSummarySchema);
  return { exams: parsed.items, pagination: parsed.pagination };
}

export async function getExam(
  tenantSlug: string,
  examPublicId: string,
  signal?: AbortSignal,
): Promise<ExamDetail> {
  const response = await apiClient.get<unknown>(examsPath(tenantSlug, examPublicId), { signal });
  return parseApiResponse(response.data, examDetailSchema).data;
}

export async function createExam(tenantSlug: string, input: CreateExamInput): Promise<ExamDetail> {
  const response = await apiClient.post<unknown>(examsPath(tenantSlug), {
    class_id: input.class_id,
    title: input.title,
    description: blankToNull(input.description),
    instructions: blankToNull(input.instructions),
    maximum_marks: input.maximum_marks,
    opens_at_local: blankToNull(input.opens_at_local),
    closes_at_local: blankToNull(input.closes_at_local),
  });
  return parseApiResponse(response.data, examDetailSchema).data;
}

export async function updateExam(
  tenantSlug: string,
  examPublicId: string,
  input: ExamDetailsFormValues,
): Promise<ExamDetail> {
  const response = await apiClient.patch<unknown>(examsPath(tenantSlug, examPublicId), {
    title: input.title.trim(),
    description: blankToNull(input.description),
    opens_at_local: blankToNull(input.opens_at_local),
    closes_at_local: blankToNull(input.closes_at_local),
  });
  return parseApiResponse(response.data, examDetailSchema).data;
}

export async function updateExamVersion(
  tenantSlug: string,
  examPublicId: string,
  input: { maximum_marks: string; instructions: string },
): Promise<ExamDetail> {
  const response = await apiClient.patch<unknown>(examsPath(tenantSlug, examPublicId, "/version"), {
    maximum_marks: input.maximum_marks.trim(),
    instructions: blankToNull(input.instructions),
  });
  return parseApiResponse(response.data, examDetailSchema).data;
}

export async function saveQuestions(
  tenantSlug: string,
  examPublicId: string,
  input: QuestionsInput,
): Promise<ExamDetail> {
  const response = await apiClient.put<unknown>(examsPath(tenantSlug, examPublicId, "/questions"), {
    questions: input.questions.map((question) => ({
      ...(question.public_id ? { public_id: question.public_id } : {}),
      question_code: question.question_code,
      question_text: blankToNull(question.question_text),
      instructions: blankToNull(question.instructions),
      maximum_marks: question.maximum_marks,
    })),
  });
  return parseApiResponse(response.data, examDetailSchema).data;
}

export async function transitionExam(
  tenantSlug: string,
  examPublicId: string,
  transition: ExamTransition,
): Promise<ExamDetail> {
  const response = await apiClient.post<unknown>(
    examsPath(tenantSlug, examPublicId, `/${transition}`),
  );
  return parseApiResponse(response.data, examDetailSchema).data;
}

/* ------------------------------------------------------------------ */
/* Files                                                               */
/* ------------------------------------------------------------------ */

export async function uploadExamFile(
  tenantSlug: string,
  examPublicId: string,
  purpose: FilePurpose,
  file: File,
  onProgress?: (percent: number) => void,
): Promise<ExamFile> {
  const form = new FormData();
  form.append("purpose", purpose);
  form.append("file", file);

  const response = await apiClient.post<unknown>(
    examsPath(tenantSlug, examPublicId, "/files"),
    form,
    {
      // Uploads of a few MB can exceed the default request timeout.
      timeout: 120_000,
      onUploadProgress: (event) => {
        if (onProgress && event.total) onProgress(Math.round((event.loaded / event.total) * 100));
      },
    },
  );
  return parseApiResponse(response.data, examFileSchema).data;
}

export async function removeExamFile(
  tenantSlug: string,
  examPublicId: string,
  filePublicId: string,
): Promise<void> {
  await apiClient.delete(
    examsPath(tenantSlug, examPublicId, `/files/${encodeURIComponent(filePublicId)}`),
  );
}

/**
 * Fetches a private file with the session cookie. The bytes stay in memory
 * as a Blob for preview or download; no storage URL is ever exposed.
 */
export async function fetchExamFile(
  tenantSlug: string,
  examPublicId: string,
  filePublicId: string,
  inline: boolean,
): Promise<Blob> {
  const response = await apiClient.get<Blob>(
    examsPath(tenantSlug, examPublicId, `/files/${encodeURIComponent(filePublicId)}`),
    {
      params: inline ? { disposition: "inline" } : undefined,
      responseType: "blob",
      timeout: 120_000,
    },
  );
  return response.data;
}

/* ------------------------------------------------------------------ */
/* Marking schemes and extraction                                     */
/* ------------------------------------------------------------------ */

function schemesPath(tenantSlug: string, examPublicId: string, suffix = "") {
  return examsPath(tenantSlug, examPublicId, `/marking-schemes${suffix}`);
}

export async function listSchemes(
  tenantSlug: string,
  examPublicId: string,
  signal?: AbortSignal,
): Promise<SchemeSummary[]> {
  const response = await apiClient.get<unknown>(schemesPath(tenantSlug, examPublicId), { signal });
  return parseApiResponse(response.data, z.array(schemeSummarySchema)).data;
}

export async function getScheme(
  tenantSlug: string,
  examPublicId: string,
  schemePublicId: string,
  signal?: AbortSignal,
): Promise<SchemeDetail> {
  const response = await apiClient.get<unknown>(
    schemesPath(tenantSlug, examPublicId, `/${encodeURIComponent(schemePublicId)}`),
    { signal },
  );
  return parseApiResponse(response.data, schemeDetailSchema).data;
}

export async function createScheme(
  tenantSlug: string,
  examPublicId: string,
  basedOn: string | null,
): Promise<SchemeDetail> {
  const response = await apiClient.post<unknown>(
    schemesPath(tenantSlug, examPublicId),
    basedOn ? { based_on: basedOn } : {},
  );
  return parseApiResponse(response.data, schemeDetailSchema).data;
}

export async function saveScheme(
  tenantSlug: string,
  examPublicId: string,
  schemePublicId: string,
  lockVersion: number,
  answers: AnswerDraft[],
): Promise<SchemeDetail> {
  const clean = (values: string[]) =>
    values.map((value) => value.trim()).filter((value) => value !== "");
  const response = await apiClient.put<unknown>(
    schemesPath(tenantSlug, examPublicId, `/${encodeURIComponent(schemePublicId)}`),
    {
      lock_version: lockVersion,
      answers: answers.map((answer) => ({
        question_id: answer.question_id,
        canonical_answer: answer.canonical_answer.trim(),
        accepted_alternatives: clean(answer.accepted_alternatives),
        allowed_marks: clean(answer.allowed_marks),
        required_concepts: clean(answer.required_concepts),
        semantic_instructions: blankToNull(answer.semantic_instructions),
        incorrect_guidance: blankToNull(answer.incorrect_guidance),
        explanation: blankToNull(answer.explanation),
        tutor_notes: blankToNull(answer.tutor_notes),
        criteria: answer.criteria.map((criterion) => ({
          code: criterion.code.trim(),
          description: criterion.description.trim(),
          maximum_marks: criterion.maximum_marks.trim(),
          required_concepts: clean(criterion.required_concepts),
        })),
      })),
    },
  );
  return parseApiResponse(response.data, schemeDetailSchema).data;
}

export async function approveScheme(
  tenantSlug: string,
  examPublicId: string,
  schemePublicId: string,
  lockVersion: number,
): Promise<SchemeDetail> {
  const response = await apiClient.post<unknown>(
    schemesPath(tenantSlug, examPublicId, `/${encodeURIComponent(schemePublicId)}/approve`),
    { lock_version: lockVersion },
  );
  return parseApiResponse(response.data, schemeDetailSchema).data;
}

export async function discardScheme(
  tenantSlug: string,
  examPublicId: string,
  schemePublicId: string,
): Promise<void> {
  await apiClient.delete(
    schemesPath(tenantSlug, examPublicId, `/${encodeURIComponent(schemePublicId)}`),
  );
}

export async function listExtractions(
  tenantSlug: string,
  examPublicId: string,
  signal?: AbortSignal,
): Promise<Extraction[]> {
  const response = await apiClient.get<unknown>(
    examsPath(tenantSlug, examPublicId, "/rubric-extractions"),
    { signal },
  );
  return parseApiResponse(response.data, z.array(extractionSchema)).data;
}

export async function requestExtraction(
  tenantSlug: string,
  examPublicId: string,
): Promise<Extraction> {
  const response = await apiClient.post<unknown>(
    examsPath(tenantSlug, examPublicId, "/rubric-extractions"),
  );
  return parseApiResponse(response.data, extractionSchema).data;
}
