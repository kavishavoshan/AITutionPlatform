import { z } from "zod";

import { publicIdSchema } from "@/lib/auth/schemas";

/*
 * AIT-021 / AIT-022 response and form schemas. Every API response is
 * validated before it reaches the interface; unexpected shapes are rejected.
 */

const isoDateTime = z.iso.datetime({ offset: true });
const isoDate = z.iso.date();

/* ------------------------------------------------------------------ */
/* Students                                                            */
/* ------------------------------------------------------------------ */

export const studentStatusSchema = z.enum(["active", "inactive"]);

export const studentSchema = z.object({
  public_id: publicIdSchema,
  student_code: z.string().min(1),
  name: z.string(),
  status: studentStatusSchema,
  academic_level: z.string().nullable(),
  admitted_on: isoDate.nullable(),
  active_class_count: z.number().int().min(0),
  /** "limited" for tutors: no contact details or account state. */
  visibility: z.enum(["full", "limited"]),
  email: z.string().nullable(),
  contact_phone: z.string().nullable(),
  guardian_contact: z.string().nullable(),
  membership_public_id: publicIdSchema.nullable(),
  membership_status: z.enum(["active", "disabled"]).nullable(),
  account_status: z.enum(["active", "disabled"]).nullable(),
  credentials_issued: z.boolean().nullable(),
  password_change_pending: z.boolean().nullable(),
  registered_at: isoDateTime.nullable(),
  deactivated_at: isoDateTime.nullable(),
});

export const studentCredentialsSchema = z.object({
  student: studentSchema,
  temporary_password: z.string().min(12),
});

/* ------------------------------------------------------------------ */
/* Subjects and classes                                                */
/* ------------------------------------------------------------------ */

export const recordStatusSchema = z.enum(["active", "inactive"]);

export const subjectSummarySchema = z.object({
  public_id: publicIdSchema,
  code: z.string().min(1),
  name: z.string(),
  status: recordStatusSchema,
});

export const subjectSchema = subjectSummarySchema.extend({
  description: z.string().nullable(),
  class_count: z.number().int().min(0),
  created_at: isoDateTime.nullable(),
  updated_at: isoDateTime.nullable(),
});

export const classTutorSchema = z.object({
  membership_public_id: publicIdSchema.nullable(),
  name: z.string(),
  /** Present for administrators only. */
  eligible: z.boolean().optional(),
});

export const classSummarySchema = z.object({
  public_id: publicIdSchema,
  code: z.string().min(1),
  name: z.string(),
  academic_year: z.number().int(),
  grade_level: z.string().nullable(),
  status: recordStatusSchema,
  subject: subjectSummarySchema,
  tutor: classTutorSchema.nullable(),
});

export const classSchema = classSummarySchema.extend({
  description: z.string().nullable(),
  active_student_count: z.number().int().min(0),
  created_at: isoDateTime.nullable(),
  updated_at: isoDateTime.nullable(),
});

export const enrollmentStatusSchema = z.enum(["active", "ended"]);

export const enrollmentSchema = z.object({
  class: classSummarySchema,
  status: enrollmentStatusSchema,
  enrolled_at: isoDateTime,
  ended_at: isoDateTime.nullable(),
});

export const rosterEntrySchema = z.object({
  student: z.object({
    public_id: publicIdSchema,
    student_code: z.string(),
    name: z.string(),
    status: studentStatusSchema,
  }),
  status: enrollmentStatusSchema,
  enrolled_at: isoDateTime.nullable(),
  ended_at: isoDateTime.nullable(),
});

export const enrollResultSchema = z.object({
  enrolled_count: z.number().int().min(0),
  already_enrolled_count: z.number().int().min(0),
  class: classSchema,
});

export const myClassesSchema = z.object({
  student: z.object({
    student_code: z.string(),
    name: z.string().nullable(),
    status: studentStatusSchema,
  }),
  enrollments: z.array(enrollmentSchema),
});

/* ------------------------------------------------------------------ */
/* Bulk import                                                         */
/* ------------------------------------------------------------------ */

export const importRowErrorSchema = z.object({
  field: z.string(),
  code: z.string(),
  message: z.string(),
});

export const importPreviewSchema = z.object({
  summary: z.object({
    total: z.number().int().min(0),
    valid: z.number().int().min(0),
    invalid: z.number().int().min(0),
  }),
  rows: z.array(
    z.object({
      row: z.number().int().min(1),
      status: z.enum(["valid", "invalid"]),
      name: z.string().nullable(),
      email: z.string().nullable(),
      student_code: z.string().nullable(),
      errors: z.array(importRowErrorSchema),
    }),
  ),
});

export const importResultSchema = z.object({
  /** True when the server returned the result of an earlier submission with the same key. */
  replayed: z.boolean().optional(),
  import: z.object({
    public_id: publicIdSchema,
    total_rows: z.number().int().min(0),
    created_count: z.number().int().min(0),
    failed_count: z.number().int().min(0),
    completed_at: isoDateTime,
  }),
  students: z.array(
    z.object({
      row: z.number().int(),
      public_id: publicIdSchema,
      student_code: z.string(),
      name: z.string(),
    }),
  ),
});

/* ------------------------------------------------------------------ */
/* Forms (mirror the backend rules; the backend remains authoritative) */
/* ------------------------------------------------------------------ */

const CODE_PATTERN = /^[A-Za-z0-9][A-Za-z0-9\-_/.]*$/;
const PHONE_PATTERN = /^\+?[0-9][0-9 ()-]{5,29}$/;
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

const optionalText = (max: number, key: string) => z.string().trim().max(max, key);

const optionalCode = (max: number) =>
  z
    .string()
    .trim()
    .max(max, "academics.validation.codeTooLong")
    .refine(
      (value) => value === "" || CODE_PATTERN.test(value),
      "academics.validation.codeInvalid",
    );

const optionalPhone = z
  .string()
  .trim()
  .refine(
    (value) => value === "" || PHONE_PATTERN.test(value),
    "tenantUsers.validation.phoneInvalid",
  );

const optionalDate = z
  .string()
  .trim()
  .refine(
    (value) => value === "" || (DATE_PATTERN.test(value) && !Number.isNaN(Date.parse(value))),
    "academics.validation.dateInvalid",
  );

const requiredName = z
  .string()
  .trim()
  .min(1, "tenantUsers.validation.nameRequired")
  .max(150, "tenantUsers.validation.nameTooLong");

export const registerStudentFormSchema = z.object({
  name: requiredName,
  email: z
    .string()
    .trim()
    .min(1, "tenantUsers.validation.emailRequired")
    .max(254, "tenantUsers.validation.emailInvalid")
    .pipe(z.email("tenantUsers.validation.emailInvalid")),
  student_code: optionalCode(50),
  contact_phone: optionalPhone,
  guardian_contact: optionalText(100, "academics.validation.guardianTooLong"),
  academic_level: optionalText(50, "academics.validation.levelTooLong"),
  admitted_on: optionalDate,
});

export const studentProfileFormSchema = registerStudentFormSchema
  .omit({ name: true, email: true })
  .extend({ display_name: requiredName });

const requiredCode = (max: number) =>
  z
    .string()
    .trim()
    .min(1, "academics.validation.codeRequired")
    .max(max, "academics.validation.codeTooLong")
    .regex(CODE_PATTERN, "academics.validation.codeInvalid");

export const subjectFormSchema = z.object({
  code: requiredCode(30),
  name: requiredName,
  description: optionalText(2000, "academics.validation.descriptionTooLong"),
});

export const classFormSchema = z.object({
  subject_id: z.string().min(1, "academics.validation.subjectRequired"),
  code: requiredCode(30),
  name: requiredName,
  academic_year: z
    .number({ error: "academics.validation.yearInvalid" })
    .int("academics.validation.yearInvalid")
    .min(2000, "academics.validation.yearInvalid")
    .max(2100, "academics.validation.yearInvalid"),
  grade_level: optionalText(50, "academics.validation.levelTooLong"),
  description: optionalText(2000, "academics.validation.descriptionTooLong"),
  tutor_membership_id: z.string(),
});
