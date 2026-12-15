import { z } from "zod";

import { apiClient } from "@/lib/api-client";
import { ApiError } from "@/lib/api/api-error";
import { API_ERROR_CODES } from "@/constants/api-errors";
import { parseApiResponse, parsePaginatedApiResponse } from "@/lib/api/parse-response";
import {
  rosterMetaSchema,
  rosterRowSchema,
  staffSubmissionSchema,
  studentExamDetailSchema,
  studentExamSummarySchema,
  submissionHistoryItemSchema,
  submissionSchema,
} from "@/lib/submissions/schemas";
import type { PaginationMeta } from "@/types/api";
import type {
  RosterFilters,
  RosterMeta,
  RosterRow,
  StaffSubmission,
  StudentExamDetail,
  StudentExamFilters,
  StudentExamSummary,
  Submission,
  SubmissionHistoryItem,
} from "@/types/submissions";

const tenantPath = (slug: string) => `/tenants/${encodeURIComponent(slug)}`;
const myExamPath = (slug: string, examId?: string, suffix = "") =>
  `${tenantPath(slug)}/my/exams${examId ? `/${encodeURIComponent(examId)}` : ""}${suffix}`;
const mySubmissionPath = (slug: string, submissionId?: string, suffix = "") =>
  `${tenantPath(slug)}/my/submissions${submissionId ? `/${encodeURIComponent(submissionId)}` : ""}${suffix}`;
const staffPath = (slug: string, examId: string, suffix = "") =>
  `${tenantPath(slug)}/exams/${encodeURIComponent(examId)}/submissions${suffix}`;

/* Student portal ------------------------------------------------------ */

export async function listMyExams(
  slug: string,
  filters: StudentExamFilters,
  perPage: number,
  signal?: AbortSignal,
): Promise<{ exams: StudentExamSummary[]; pagination: PaginationMeta }> {
  const params: Record<string, string | number> = { page: filters.page, per_page: perPage };
  if (filters.search.trim() !== "") params.search = filters.search.trim();
  if (filters.availability !== "all") params.availability = filters.availability;

  const response = await apiClient.get<unknown>(myExamPath(slug), { params, signal });
  const parsed = parsePaginatedApiResponse(response.data, studentExamSummarySchema);
  return { exams: parsed.items, pagination: parsed.pagination };
}

export async function getMyExam(
  slug: string,
  examId: string,
  signal?: AbortSignal,
): Promise<StudentExamDetail> {
  const response = await apiClient.get<unknown>(myExamPath(slug, examId), { signal });
  return parseApiResponse(response.data, studentExamDetailSchema).data;
}

/** Question paper as an in-memory Blob (never a storage URL). */
export async function fetchQuestionPaper(
  slug: string,
  examId: string,
  fileId: string,
  inline: boolean,
): Promise<Blob> {
  const response = await apiClient.get<Blob>(
    myExamPath(slug, examId, `/files/${encodeURIComponent(fileId)}`),
    {
      params: inline ? { disposition: "inline" } : undefined,
      responseType: "blob",
      timeout: 120_000,
    },
  );
  return response.data;
}

export async function startSubmission(slug: string, examId: string): Promise<Submission> {
  const response = await apiClient.post<unknown>(myExamPath(slug, examId, "/submissions"));
  return parseApiResponse(response.data, submissionSchema).data;
}

export async function listMySubmissions(
  slug: string,
  page: number,
  perPage: number,
  signal?: AbortSignal,
): Promise<{ submissions: SubmissionHistoryItem[]; pagination: PaginationMeta }> {
  const response = await apiClient.get<unknown>(mySubmissionPath(slug), {
    params: { page, per_page: perPage },
    signal,
  });
  const parsed = parsePaginatedApiResponse(response.data, submissionHistoryItemSchema);
  return { submissions: parsed.items, pagination: parsed.pagination };
}

export async function getMySubmission(
  slug: string,
  submissionId: string,
  signal?: AbortSignal,
): Promise<Submission> {
  const response = await apiClient.get<unknown>(mySubmissionPath(slug, submissionId), { signal });
  return parseApiResponse(response.data, submissionSchema).data;
}

export async function uploadAnswerFile(
  slug: string,
  submissionId: string,
  file: File,
  onProgress?: (percent: number) => void,
): Promise<Submission> {
  const form = new FormData();
  form.append("file", file);
  const response = await apiClient.post<unknown>(
    mySubmissionPath(slug, submissionId, "/files"),
    form,
    {
      timeout: 120_000,
      onUploadProgress: (event) => {
        if (onProgress && event.total) onProgress(Math.round((event.loaded / event.total) * 100));
      },
    },
  );
  return parseApiResponse(response.data, submissionSchema).data;
}

export async function removeAnswerFile(
  slug: string,
  submissionId: string,
  fileId: string,
): Promise<Submission> {
  const response = await apiClient.delete<unknown>(
    mySubmissionPath(slug, submissionId, `/files/${encodeURIComponent(fileId)}`),
  );
  return parseApiResponse(response.data, submissionSchema).data;
}

export async function reorderAnswerFiles(
  slug: string,
  submissionId: string,
  files: string[],
  lockVersion: number,
): Promise<Submission> {
  const response = await apiClient.put<unknown>(
    mySubmissionPath(slug, submissionId, "/files/order"),
    {
      files,
      lock_version: lockVersion,
    },
  );
  return parseApiResponse(response.data, submissionSchema).data;
}

export async function finalizeSubmission(
  slug: string,
  submissionId: string,
  lockVersion: number,
): Promise<Submission> {
  const response = await apiClient.post<unknown>(
    mySubmissionPath(slug, submissionId, "/finalize"),
    {
      lock_version: lockVersion,
      confirm: true,
    },
  );
  return parseApiResponse(response.data, submissionSchema).data;
}

export async function discardSubmission(slug: string, submissionId: string): Promise<void> {
  await apiClient.delete(mySubmissionPath(slug, submissionId));
}

export async function fetchMyAnswerFile(
  slug: string,
  submissionId: string,
  fileId: string,
  inline: boolean,
): Promise<Blob> {
  const response = await apiClient.get<Blob>(
    mySubmissionPath(slug, submissionId, `/files/${encodeURIComponent(fileId)}`),
    {
      params: inline ? { disposition: "inline" } : undefined,
      responseType: "blob",
      timeout: 120_000,
    },
  );
  return response.data;
}

/* Staff monitoring ---------------------------------------------------- */

export async function listExamSubmissions(
  slug: string,
  examId: string,
  filters: RosterFilters,
  perPage: number,
  signal?: AbortSignal,
): Promise<{ rows: RosterRow[]; pagination: PaginationMeta; meta: RosterMeta }> {
  const params: Record<string, string | number> = { page: filters.page, per_page: perPage };
  if (filters.search.trim() !== "") params.search = filters.search.trim();
  if (filters.status !== "all") params.status = filters.status;

  const response = await apiClient.get<unknown>(staffPath(slug, examId), { params, signal });
  const parsed = parsePaginatedApiResponse(response.data, rosterRowSchema);
  const meta = z.object({ meta: rosterMetaSchema }).safeParse(response.data);

  if (!meta.success) {
    throw new ApiError("The server returned an invalid response.", {
      code: API_ERROR_CODES.INVALID_RESPONSE,
      requestId: parsed.requestId,
    });
  }

  return { rows: parsed.items, pagination: parsed.pagination, meta: meta.data.meta };
}

export async function getExamSubmission(
  slug: string,
  examId: string,
  submissionId: string,
  signal?: AbortSignal,
): Promise<StaffSubmission> {
  const response = await apiClient.get<unknown>(
    staffPath(slug, examId, `/${encodeURIComponent(submissionId)}`),
    {
      signal,
    },
  );
  return parseApiResponse(response.data, staffSubmissionSchema).data;
}

export async function fetchStaffAnswerFile(
  slug: string,
  examId: string,
  submissionId: string,
  fileId: string,
  inline: boolean,
): Promise<Blob> {
  const response = await apiClient.get<Blob>(
    staffPath(
      slug,
      examId,
      `/${encodeURIComponent(submissionId)}/files/${encodeURIComponent(fileId)}`,
    ),
    {
      params: inline ? { disposition: "inline" } : undefined,
      responseType: "blob",
      timeout: 120_000,
    },
  );
  return response.data;
}

export async function allowResubmission(
  slug: string,
  examId: string,
  studentId: string,
): Promise<{ attempts_allowed: number }> {
  const response = await apiClient.post<unknown>(
    `${tenantPath(slug)}/exams/${encodeURIComponent(examId)}/students/${encodeURIComponent(studentId)}/resubmission`,
    {},
  );
  return parseApiResponse(
    response.data,
    z.object({
      student: z.string(),
      attempts_allowed: z.number().int(),
      attempts_used: z.number().int(),
    }),
  ).data;
}
