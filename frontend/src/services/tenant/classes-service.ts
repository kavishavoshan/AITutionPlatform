import { apiClient } from "@/lib/api-client";
import { parseApiResponse, parsePaginatedApiResponse } from "@/lib/api/parse-response";
import {
  classSchema,
  enrollResultSchema,
  myClassesSchema,
  rosterEntrySchema,
  subjectSchema,
} from "@/lib/academics/schemas";
import type { PaginationMeta } from "@/types/api";
import type {
  ClassInput,
  ClassListFilters,
  Classroom,
  EnrollResult,
  MyClasses,
  RosterEntry,
  Subject,
  SubjectInput,
  SubjectListFilters,
} from "@/types/academics";

function tenantPath(tenantSlug: string, path: string) {
  return `/tenants/${encodeURIComponent(tenantSlug)}${path}`;
}

const emptyToNull = (value: string) => (value.trim() === "" ? null : value.trim());

/* ------------------------------------------------------------------ */
/* Subjects                                                            */
/* ------------------------------------------------------------------ */

export async function listSubjects(
  tenantSlug: string,
  filters: SubjectListFilters,
  perPage: number,
  signal?: AbortSignal,
): Promise<{ subjects: Subject[]; pagination: PaginationMeta }> {
  const params: Record<string, string | number> = { page: filters.page, per_page: perPage };

  if (filters.search.trim() !== "") params.search = filters.search.trim();
  if (filters.status !== "all") params.status = filters.status;

  const response = await apiClient.get<unknown>(tenantPath(tenantSlug, "/subjects"), {
    params,
    signal,
  });
  const parsed = parsePaginatedApiResponse(response.data, subjectSchema);

  return { subjects: parsed.items, pagination: parsed.pagination };
}

export async function saveSubject(
  tenantSlug: string,
  subjectPublicId: string | null,
  input: SubjectInput,
): Promise<Subject> {
  const body = { code: input.code, name: input.name, description: emptyToNull(input.description) };
  const response = subjectPublicId
    ? await apiClient.patch<unknown>(
        tenantPath(tenantSlug, `/subjects/${encodeURIComponent(subjectPublicId)}`),
        body,
      )
    : await apiClient.post<unknown>(tenantPath(tenantSlug, "/subjects"), body);

  return parseApiResponse(response.data, subjectSchema).data;
}

export async function setSubjectActive(
  tenantSlug: string,
  subjectPublicId: string,
  active: boolean,
): Promise<Subject> {
  const response = await apiClient.post<unknown>(
    tenantPath(
      tenantSlug,
      `/subjects/${encodeURIComponent(subjectPublicId)}/${active ? "activate" : "deactivate"}`,
    ),
  );

  return parseApiResponse(response.data, subjectSchema).data;
}

/* ------------------------------------------------------------------ */
/* Classes                                                             */
/* ------------------------------------------------------------------ */

function classPath(tenantSlug: string, classPublicId: string, suffix = "") {
  return tenantPath(tenantSlug, `/classes/${encodeURIComponent(classPublicId)}${suffix}`);
}

export async function listClasses(
  tenantSlug: string,
  filters: ClassListFilters,
  perPage: number,
  signal?: AbortSignal,
): Promise<{ classes: Classroom[]; pagination: PaginationMeta }> {
  const params: Record<string, string | number> = { page: filters.page, per_page: perPage };

  if (filters.search.trim() !== "") params.search = filters.search.trim();
  if (filters.status !== "all") params.status = filters.status;
  if (filters.subjectId !== "") params.subject = filters.subjectId;

  const response = await apiClient.get<unknown>(tenantPath(tenantSlug, "/classes"), {
    params,
    signal,
  });
  const parsed = parsePaginatedApiResponse(response.data, classSchema);

  return { classes: parsed.items, pagination: parsed.pagination };
}

export async function getClass(
  tenantSlug: string,
  classPublicId: string,
  signal?: AbortSignal,
): Promise<Classroom> {
  const response = await apiClient.get<unknown>(classPath(tenantSlug, classPublicId), { signal });

  return parseApiResponse(response.data, classSchema).data;
}

export async function saveClass(
  tenantSlug: string,
  classPublicId: string | null,
  input: ClassInput,
): Promise<Classroom> {
  const body = {
    subject_id: input.subject_id,
    code: input.code,
    name: input.name,
    academic_year: input.academic_year,
    grade_level: emptyToNull(input.grade_level),
    description: emptyToNull(input.description),
  };

  const response = classPublicId
    ? await apiClient.patch<unknown>(classPath(tenantSlug, classPublicId), body)
    : await apiClient.post<unknown>(tenantPath(tenantSlug, "/classes"), {
        ...body,
        tutor_membership_id: emptyToNull(input.tutor_membership_id),
      });

  return parseApiResponse(response.data, classSchema).data;
}

export async function setClassActive(
  tenantSlug: string,
  classPublicId: string,
  active: boolean,
): Promise<Classroom> {
  const response = await apiClient.post<unknown>(
    classPath(tenantSlug, classPublicId, active ? "/activate" : "/deactivate"),
  );

  return parseApiResponse(response.data, classSchema).data;
}

export async function setClassTutor(
  tenantSlug: string,
  classPublicId: string,
  tutorMembershipPublicId: string | null,
): Promise<Classroom> {
  const response = tutorMembershipPublicId
    ? await apiClient.put<unknown>(classPath(tenantSlug, classPublicId, "/tutor"), {
        tutor_membership_id: tutorMembershipPublicId,
      })
    : await apiClient.delete<unknown>(classPath(tenantSlug, classPublicId, "/tutor"));

  return parseApiResponse(response.data, classSchema).data;
}

export async function getRoster(
  tenantSlug: string,
  classPublicId: string,
  status: "all" | "active" | "ended",
  page: number,
  perPage: number,
  signal?: AbortSignal,
): Promise<{ entries: RosterEntry[]; pagination: PaginationMeta }> {
  const params: Record<string, string | number> = { page, per_page: perPage };

  if (status !== "all") params.status = status;

  const response = await apiClient.get<unknown>(classPath(tenantSlug, classPublicId, "/students"), {
    params,
    signal,
  });
  const parsed = parsePaginatedApiResponse(response.data, rosterEntrySchema);

  return { entries: parsed.items, pagination: parsed.pagination };
}

export async function enrollStudents(
  tenantSlug: string,
  classPublicId: string,
  studentPublicIds: string[],
): Promise<EnrollResult> {
  const response = await apiClient.post<unknown>(
    classPath(tenantSlug, classPublicId, "/students"),
    {
      student_ids: studentPublicIds,
    },
  );

  return parseApiResponse(response.data, enrollResultSchema).data;
}

export async function endEnrollment(
  tenantSlug: string,
  classPublicId: string,
  studentPublicId: string,
  reason?: string,
): Promise<Classroom> {
  const response = await apiClient.post<unknown>(
    classPath(tenantSlug, classPublicId, `/students/${encodeURIComponent(studentPublicId)}/end`),
    { reason: reason && reason.trim() !== "" ? reason.trim() : null },
  );

  return parseApiResponse(response.data, classSchema).data;
}

export async function getMyClasses(tenantSlug: string, signal?: AbortSignal): Promise<MyClasses> {
  const response = await apiClient.get<unknown>(tenantPath(tenantSlug, "/my/classes"), { signal });

  return parseApiResponse(response.data, myClassesSchema).data;
}
