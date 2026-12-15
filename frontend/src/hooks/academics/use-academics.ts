"use client";

import { keepPreviousData, useQuery, useQueryClient } from "@tanstack/react-query";

import { useActiveTenant } from "@/features/auth/components/active-tenant-provider";
import { useSession } from "@/hooks/auth/use-session";
import { useTenantMutation } from "@/hooks/tenant-admin/use-tenant-mutation";
import { queryKeys } from "@/lib/query-keys";
import {
  endEnrollment,
  enrollStudents,
  getClass,
  getMyClasses,
  getRoster,
  listClasses,
  listSubjects,
  saveClass,
  saveSubject,
  setClassActive,
  setClassTutor,
  setSubjectActive,
} from "@/services/tenant/classes-service";
import {
  executeStudentImport,
  getStudent,
  getStudentClasses,
  issueTemporaryPassword,
  listStudents,
  previewStudentImport,
  registerStudent,
  setStudentActive,
  updateStudent,
} from "@/services/tenant/students-service";
import type {
  ClassInput,
  ClassListFilters,
  Classroom,
  EnrollResult,
  ImportPreview,
  ImportResult,
  RegisterStudentInput,
  Student,
  StudentCredentials,
  StudentListFilters,
  StudentProfileInput,
  Subject,
  SubjectInput,
  SubjectListFilters,
} from "@/types/academics";

export const ACADEMIC_PAGE_SIZE = 20;

/*
 * Cache keys are scoped by tenant and signed-in user (academicKey), and the
 * private query cache is also cleared when the user changes or another
 * tenant is selected, so one user's or tenant's academic data is never shown
 * to another. Mutations are bound to the
 * tenant active when they start (useTenantMutation) and invalidate only the
 * resources they can change.
 */

const RESOURCES = {
  students: "students",
  studentClasses: "student-classes",
  subjects: "subjects",
  classes: "classes",
  roster: "class-roster",
  myClasses: "my-classes",
} as const;

interface AcademicScope {
  publicId: string;
  userId: string;
}

/**
 * Query key for academic data: tenant first (so tenant-wide invalidation and
 * tenant switching keep working), then the signed-in user, so one user's
 * scoped view (owner, tutor, student) is never served to another.
 */
export function academicKey(
  scope: AcademicScope,
  resource: string,
  kind: "list" | "detail" | "self",
  value: unknown = null,
) {
  return [
    ...queryKeys.tenantResource(scope.publicId, resource),
    "user",
    scope.userId,
    kind,
    value,
  ] as const;
}

/** Tenant and signed-in user for scoped query keys (shared with examination hooks). */
export function useAcademicScope() {
  return useTenantRef();
}

function useTenantRef() {
  const context = useActiveTenant();
  const { user } = useSession();
  const userId = user?.public_id ?? "";

  // No queries run without both a tenant and a signed-in user.
  return context && userId !== ""
    ? { slug: context.tenant.slug, publicId: context.tenant.public_id, userId }
    : { slug: "", publicId: "", userId: "" };
}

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

/* ------------------------------------------------------------------ */
/* Students                                                            */
/* ------------------------------------------------------------------ */

export function useStudents(filters: StudentListFilters, enabled = true) {
  const tenant = useTenantRef();

  return useQuery({
    queryKey: academicKey(tenant, RESOURCES.students, "list", { ...filters }),
    queryFn: ({ signal }) => listStudents(tenant.slug, filters, ACADEMIC_PAGE_SIZE, signal),
    enabled: enabled && tenant.slug !== "",
    placeholderData: keepPreviousData,
    staleTime: 15_000,
  });
}

export function useStudent(studentPublicId: string) {
  const tenant = useTenantRef();

  return useQuery({
    queryKey: academicKey(tenant, RESOURCES.students, "detail", studentPublicId),
    queryFn: ({ signal }) => getStudent(tenant.slug, studentPublicId, signal),
    enabled: tenant.slug !== "" && studentPublicId !== "",
  });
}

export function useStudentClasses(studentPublicId: string) {
  const tenant = useTenantRef();

  return useQuery({
    queryKey: academicKey(tenant, RESOURCES.studentClasses, "detail", studentPublicId),
    queryFn: ({ signal }) => getStudentClasses(tenant.slug, studentPublicId, signal),
    enabled: tenant.slug !== "" && studentPublicId !== "",
  });
}

function useApplyStudent() {
  const client = useQueryClient();
  const invalidate = useInvalidate();
  const { userId } = useTenantRef();

  return (student: Student, tenantPublicId: string) => {
    client.setQueryData(
      academicKey(
        { publicId: tenantPublicId, userId },
        RESOURCES.students,
        "detail",
        student.public_id,
      ),
      student,
    );
    invalidate(tenantPublicId, RESOURCES.students, RESOURCES.roster);
  };
}

export function useRegisterStudent() {
  const apply = useApplyStudent();

  return useTenantMutation<StudentCredentials, RegisterStudentInput>({
    mutationFn: (tenant, input) => registerStudent(tenant.slug, input),
    onCurrentSuccess: (created, scope) => apply(created.student, scope.tenantPublicId),
    // The response holds a one-time temporary password.
    gcTime: 0,
  });
}

export function useUpdateStudent(studentPublicId: string) {
  const apply = useApplyStudent();

  return useTenantMutation<Student, StudentProfileInput>({
    mutationFn: (tenant, input) => updateStudent(tenant.slug, studentPublicId, input),
    onCurrentSuccess: (student, scope) => apply(student, scope.tenantPublicId),
  });
}

export function useSetStudentActive(studentPublicId: string) {
  const apply = useApplyStudent();

  return useTenantMutation<Student, { active: boolean; reason?: string }>({
    mutationFn: (tenant, { active, reason }) =>
      setStudentActive(tenant.slug, studentPublicId, active, reason),
    onCurrentSuccess: (student, scope) => apply(student, scope.tenantPublicId),
  });
}

export function useIssueTemporaryPassword(studentPublicId: string) {
  const apply = useApplyStudent();

  return useTenantMutation<StudentCredentials, void>({
    mutationFn: (tenant) => issueTemporaryPassword(tenant.slug, studentPublicId),
    onCurrentSuccess: (issued, scope) => apply(issued.student, scope.tenantPublicId),
    gcTime: 0,
  });
}

export function usePreviewStudentImport() {
  return useTenantMutation<ImportPreview, File>({
    mutationFn: (tenant, file) => previewStudentImport(tenant.slug, file),
    gcTime: 0,
  });
}

export function useExecuteStudentImport() {
  const invalidate = useInvalidate();

  return useTenantMutation<ImportResult, { file: File; idempotencyKey: string }>({
    mutationFn: (tenant, { file, idempotencyKey }) =>
      executeStudentImport(tenant.slug, file, idempotencyKey),
    onCurrentSuccess: (_result, scope) => invalidate(scope.tenantPublicId, RESOURCES.students),
    gcTime: 0,
  });
}

/* ------------------------------------------------------------------ */
/* Subjects                                                            */
/* ------------------------------------------------------------------ */

export function useSubjects(
  filters: SubjectListFilters,
  enabled = true,
  perPage = ACADEMIC_PAGE_SIZE,
) {
  const tenant = useTenantRef();

  return useQuery({
    queryKey: academicKey(tenant, RESOURCES.subjects, "list", {
      ...filters,
      perPage,
    }),
    queryFn: ({ signal }) => listSubjects(tenant.slug, filters, perPage, signal),
    enabled: enabled && tenant.slug !== "",
    placeholderData: keepPreviousData,
    staleTime: 15_000,
  });
}

export function useSaveSubject(subjectPublicId: string | null) {
  const invalidate = useInvalidate();

  return useTenantMutation<Subject, SubjectInput>({
    mutationFn: (tenant, input) => saveSubject(tenant.slug, subjectPublicId, input),
    onCurrentSuccess: (_subject, scope) =>
      invalidate(scope.tenantPublicId, RESOURCES.subjects, RESOURCES.classes),
  });
}

export function useSetSubjectActive() {
  const invalidate = useInvalidate();

  return useTenantMutation<Subject, { subjectPublicId: string; active: boolean }>({
    mutationFn: (tenant, { subjectPublicId, active }) =>
      setSubjectActive(tenant.slug, subjectPublicId, active),
    onCurrentSuccess: (_subject, scope) =>
      invalidate(scope.tenantPublicId, RESOURCES.subjects, RESOURCES.classes),
  });
}

/* ------------------------------------------------------------------ */
/* Classes                                                             */
/* ------------------------------------------------------------------ */

export function useClasses(filters: ClassListFilters) {
  const tenant = useTenantRef();

  return useQuery({
    queryKey: academicKey(tenant, RESOURCES.classes, "list", { ...filters }),
    queryFn: ({ signal }) => listClasses(tenant.slug, filters, ACADEMIC_PAGE_SIZE, signal),
    enabled: tenant.slug !== "",
    placeholderData: keepPreviousData,
    staleTime: 15_000,
  });
}

export function useClass(classPublicId: string) {
  const tenant = useTenantRef();

  return useQuery({
    queryKey: academicKey(tenant, RESOURCES.classes, "detail", classPublicId),
    queryFn: ({ signal }) => getClass(tenant.slug, classPublicId, signal),
    enabled: tenant.slug !== "" && classPublicId !== "",
  });
}

export function useRoster(classPublicId: string, status: "all" | "active" | "ended", page: number) {
  const tenant = useTenantRef();

  return useQuery({
    queryKey: academicKey(tenant, RESOURCES.roster, "list", {
      classPublicId,
      status,
      page,
    }),
    queryFn: ({ signal }) =>
      getRoster(tenant.slug, classPublicId, status, page, ACADEMIC_PAGE_SIZE, signal),
    enabled: tenant.slug !== "" && classPublicId !== "",
    placeholderData: keepPreviousData,
  });
}

function useApplyClass() {
  const client = useQueryClient();
  const invalidate = useInvalidate();
  const { userId } = useTenantRef();

  return (classroom: Classroom, tenantPublicId: string, ...also: string[]) => {
    client.setQueryData(
      academicKey(
        { publicId: tenantPublicId, userId },
        RESOURCES.classes,
        "detail",
        classroom.public_id,
      ),
      classroom,
    );
    invalidate(tenantPublicId, RESOURCES.classes, ...also);
  };
}

export function useSaveClass(classPublicId: string | null) {
  const apply = useApplyClass();

  return useTenantMutation<Classroom, ClassInput>({
    mutationFn: (tenant, input) => saveClass(tenant.slug, classPublicId, input),
    onCurrentSuccess: (classroom, scope) =>
      apply(classroom, scope.tenantPublicId, RESOURCES.subjects, RESOURCES.studentClasses),
  });
}

export function useSetClassActive(classPublicId: string) {
  const apply = useApplyClass();

  return useTenantMutation<Classroom, boolean>({
    mutationFn: (tenant, active) => setClassActive(tenant.slug, classPublicId, active),
    onCurrentSuccess: (classroom, scope) =>
      apply(classroom, scope.tenantPublicId, RESOURCES.studentClasses),
  });
}

export function useSetClassTutor(classPublicId: string) {
  const apply = useApplyClass();

  return useTenantMutation<Classroom, string | null>({
    mutationFn: (tenant, tutor) => setClassTutor(tenant.slug, classPublicId, tutor),
    onCurrentSuccess: (classroom, scope) =>
      apply(classroom, scope.tenantPublicId, RESOURCES.studentClasses),
  });
}

export function useEnrollStudents(classPublicId: string) {
  const apply = useApplyClass();

  return useTenantMutation<EnrollResult, string[]>({
    mutationFn: (tenant, studentIds) => enrollStudents(tenant.slug, classPublicId, studentIds),
    onCurrentSuccess: (result, scope) =>
      apply(
        result.class,
        scope.tenantPublicId,
        RESOURCES.roster,
        RESOURCES.students,
        RESOURCES.studentClasses,
      ),
  });
}

export function useEndEnrollment(classPublicId: string) {
  const apply = useApplyClass();

  return useTenantMutation<Classroom, { studentPublicId: string; reason?: string }>({
    mutationFn: (tenant, { studentPublicId, reason }) =>
      endEnrollment(tenant.slug, classPublicId, studentPublicId, reason),
    onCurrentSuccess: (classroom, scope) =>
      apply(
        classroom,
        scope.tenantPublicId,
        RESOURCES.roster,
        RESOURCES.students,
        RESOURCES.studentClasses,
      ),
  });
}

/* ------------------------------------------------------------------ */
/* Student self-service                                                */
/* ------------------------------------------------------------------ */

export function useMyClasses() {
  const tenant = useTenantRef();

  return useQuery({
    queryKey: academicKey(tenant, RESOURCES.myClasses, "self"),
    queryFn: ({ signal }) => getMyClasses(tenant.slug, signal),
    enabled: tenant.slug !== "",
  });
}
