import { z } from "zod";

import { apiClient } from "@/lib/api-client";
import { parseApiResponse, parsePaginatedApiResponse } from "@/lib/api/parse-response";
import {
  enrollmentSchema,
  importPreviewSchema,
  importResultSchema,
  studentCredentialsSchema,
  studentSchema,
} from "@/lib/academics/schemas";
import type { PaginationMeta } from "@/types/api";
import type {
  Enrollment,
  ImportPreview,
  ImportResult,
  RegisterStudentInput,
  Student,
  StudentCredentials,
  StudentListFilters,
  StudentProfileInput,
} from "@/types/academics";

export interface StudentPage {
  students: Student[];
  pagination: PaginationMeta;
}

function studentsPath(tenantSlug: string, suffix = "") {
  return `/tenants/${encodeURIComponent(tenantSlug)}/students${suffix}`;
}

function studentPath(tenantSlug: string, studentPublicId: string, suffix = "") {
  return studentsPath(tenantSlug, `/${encodeURIComponent(studentPublicId)}${suffix}`);
}

const emptyToNull = (value: string) => (value.trim() === "" ? null : value.trim());

export async function listStudents(
  tenantSlug: string,
  filters: StudentListFilters,
  perPage: number,
  signal?: AbortSignal,
): Promise<StudentPage> {
  const params: Record<string, string | number> = { page: filters.page, per_page: perPage };

  if (filters.search.trim() !== "") params.search = filters.search.trim();
  if (filters.status !== "all") params.status = filters.status;
  if (filters.classId) params.class = filters.classId;
  if (filters.notInClassId) params.not_in_class = filters.notInClassId;

  const response = await apiClient.get<unknown>(studentsPath(tenantSlug), { params, signal });
  const parsed = parsePaginatedApiResponse(response.data, studentSchema);

  return { students: parsed.items, pagination: parsed.pagination };
}

export async function getStudent(
  tenantSlug: string,
  studentPublicId: string,
  signal?: AbortSignal,
): Promise<Student> {
  const response = await apiClient.get<unknown>(studentPath(tenantSlug, studentPublicId), {
    signal,
  });

  return parseApiResponse(response.data, studentSchema).data;
}

export async function getStudentClasses(
  tenantSlug: string,
  studentPublicId: string,
  signal?: AbortSignal,
): Promise<Enrollment[]> {
  const response = await apiClient.get<unknown>(
    studentPath(tenantSlug, studentPublicId, "/classes"),
    {
      signal,
    },
  );

  return parseApiResponse(response.data, z.array(enrollmentSchema)).data;
}

export async function registerStudent(
  tenantSlug: string,
  input: RegisterStudentInput,
): Promise<StudentCredentials> {
  const response = await apiClient.post<unknown>(studentsPath(tenantSlug), {
    name: input.name,
    email: input.email,
    student_code: emptyToNull(input.student_code),
    contact_phone: emptyToNull(input.contact_phone),
    guardian_contact: emptyToNull(input.guardian_contact),
    academic_level: emptyToNull(input.academic_level),
    admitted_on: emptyToNull(input.admitted_on),
  });

  return parseApiResponse(response.data, studentCredentialsSchema).data;
}

export async function updateStudent(
  tenantSlug: string,
  studentPublicId: string,
  input: StudentProfileInput,
): Promise<Student> {
  const response = await apiClient.patch<unknown>(studentPath(tenantSlug, studentPublicId), {
    display_name: input.display_name,
    // An empty code keeps the current one; codes are never cleared.
    ...(input.student_code.trim() !== "" ? { student_code: input.student_code.trim() } : {}),
    contact_phone: emptyToNull(input.contact_phone),
    guardian_contact: emptyToNull(input.guardian_contact),
    academic_level: emptyToNull(input.academic_level),
    admitted_on: emptyToNull(input.admitted_on),
  });

  return parseApiResponse(response.data, studentSchema).data;
}

export async function setStudentActive(
  tenantSlug: string,
  studentPublicId: string,
  active: boolean,
  reason?: string,
): Promise<Student> {
  const response = active
    ? await apiClient.post<unknown>(studentPath(tenantSlug, studentPublicId, "/activate"))
    : await apiClient.post<unknown>(studentPath(tenantSlug, studentPublicId, "/deactivate"), {
        reason: reason && reason.trim() !== "" ? reason.trim() : null,
      });

  return parseApiResponse(response.data, studentSchema).data;
}

export async function issueTemporaryPassword(
  tenantSlug: string,
  studentPublicId: string,
): Promise<StudentCredentials> {
  const response = await apiClient.post<unknown>(
    studentPath(tenantSlug, studentPublicId, "/temporary-password"),
  );

  return parseApiResponse(response.data, studentCredentialsSchema).data;
}

export async function downloadImportTemplate(tenantSlug: string): Promise<Blob> {
  const response = await apiClient.get<Blob>(studentsPath(tenantSlug, "/import/template"), {
    responseType: "blob",
  });

  return response.data;
}

function fileForm(file: File): FormData {
  const form = new FormData();
  form.append("file", file);

  return form;
}

export async function previewStudentImport(tenantSlug: string, file: File): Promise<ImportPreview> {
  const response = await apiClient.post<unknown>(
    studentsPath(tenantSlug, "/import/preview"),
    fileForm(file),
  );

  return parseApiResponse(response.data, importPreviewSchema).data;
}

/**
 * Executes the import. The idempotency key is generated once per confirmed
 * file, so a retry or double submission cannot create students twice.
 */
export async function executeStudentImport(
  tenantSlug: string,
  file: File,
  idempotencyKey: string,
): Promise<ImportResult> {
  const response = await apiClient.post<unknown>(
    studentsPath(tenantSlug, "/import"),
    fileForm(file),
    {
      headers: { "Idempotency-Key": idempotencyKey },
    },
  );

  return parseApiResponse(response.data, importResultSchema).data;
}
