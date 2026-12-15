import type { z } from "zod";

import type {
  classFormSchema,
  classSchema,
  enrollResultSchema,
  enrollmentSchema,
  importPreviewSchema,
  importResultSchema,
  myClassesSchema,
  registerStudentFormSchema,
  rosterEntrySchema,
  studentCredentialsSchema,
  studentProfileFormSchema,
  studentSchema,
  subjectFormSchema,
  subjectSchema,
} from "@/lib/academics/schemas";

export type Student = z.infer<typeof studentSchema>;

export type StudentCredentials = z.infer<typeof studentCredentialsSchema>;

export type RegisterStudentFormValues = z.input<typeof registerStudentFormSchema>;

export type RegisterStudentInput = z.output<typeof registerStudentFormSchema>;

export type StudentProfileFormValues = z.input<typeof studentProfileFormSchema>;

export type StudentProfileInput = z.output<typeof studentProfileFormSchema>;

export type Subject = z.infer<typeof subjectSchema>;

export type SubjectFormValues = z.input<typeof subjectFormSchema>;

export type SubjectInput = z.output<typeof subjectFormSchema>;

export type Classroom = z.infer<typeof classSchema>;

export type ClassFormValues = z.input<typeof classFormSchema>;

export type ClassInput = z.output<typeof classFormSchema>;

export type Enrollment = z.infer<typeof enrollmentSchema>;

export type RosterEntry = z.infer<typeof rosterEntrySchema>;

export type EnrollResult = z.infer<typeof enrollResultSchema>;

export type MyClasses = z.infer<typeof myClassesSchema>;

export type ImportPreview = z.infer<typeof importPreviewSchema>;

export type ImportResult = z.infer<typeof importResultSchema>;

export interface StudentListFilters {
  search: string;
  status: "all" | "active" | "inactive";
  page: number;
  /** Only students actively enrolled in this class. */
  classId?: string;
  /** Only students not actively enrolled in this class (enrollment picker). */
  notInClassId?: string;
}

export interface SubjectListFilters {
  search: string;
  status: "all" | "active" | "inactive";
  page: number;
}

export interface ClassListFilters {
  search: string;
  status: "all" | "active" | "inactive";
  subjectId: string;
  page: number;
}
