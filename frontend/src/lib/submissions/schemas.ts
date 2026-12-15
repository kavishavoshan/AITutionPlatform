import { z } from "zod";

import { classSummarySchema } from "@/lib/academics/schemas";
import { publicIdSchema } from "@/lib/auth/schemas";
import { examStatusSchema } from "@/lib/exams/schemas";
import { isMark } from "@/lib/marks";

/*
 * AIT-026/027 student portal and submission schemas. Responses are
 * validated before use; unexpected shapes are rejected.
 */

const isoDateTime = z.iso.datetime({ offset: true });
const markString = z.string().refine(isMark);

export const availabilitySchema = z.enum(["upcoming", "open", "closed"]);

export const submissionStatusSchema = z.enum([
  "draft",
  "submitted",
  "queued",
  "processing",
  "needs_review",
  "completed",
  "failed",
]);

export const submissionPhaseSchema = z.enum([
  "empty",
  "inspecting",
  "has_rejected",
  "ready",
  "submitted",
  "queued",
  "processing",
  "needs_review",
  "completed",
  "failed",
]);

export const windowSchema = z.object({
  timezone: z.string(),
  opens_at: isoDateTime.nullable(),
  closes_at: isoDateTime.nullable(),
  effective_close_at: isoDateTime.nullable(),
  finalize_until: isoDateTime.nullable(),
  opens_at_local: z.string().nullable(),
  closes_at_local: z.string().nullable(),
  availability: availabilitySchema,
  server_time: isoDateTime,
});

const latestSchema = z.object({
  public_id: publicIdSchema,
  attempt_no: z.number().int(),
  status: submissionStatusSchema,
  submitted_at: isoDateTime.nullable(),
});

export const mySubmissionSummarySchema = z.object({
  state: z.union([submissionStatusSchema, z.literal("not_started")]),
  draft: publicIdSchema.nullable(),
  latest: latestSchema.nullable(),
});

export const studentExamSummarySchema = z.object({
  public_id: publicIdSchema,
  title: z.string(),
  status: examStatusSchema,
  class: classSummarySchema,
  maximum_marks: markString.nullable(),
  ...windowSchema.shape,
  my_submission: mySubmissionSummarySchema.nullable(),
});

export const studentExamDetailSchema = studentExamSummarySchema.extend({
  instructions: z.string().nullable(),
  questions: z.array(
    z.object({
      public_id: publicIdSchema,
      question_code: z.string(),
      question_text: z.string().nullable(),
      maximum_marks: markString,
    }),
  ),
  question_papers: z.array(
    z.object({
      public_id: publicIdSchema,
      original_name: z.string(),
      mime: z.string(),
      size_bytes: z.number().int(),
      page_count: z.number().int().nullable(),
    }),
  ),
  requirements: z.object({
    allowed_mime_types: z.array(z.string()),
    max_file_size_mb: z.number().int(),
    max_pages_per_file: z.number().int(),
    max_files: z.number().int(),
    max_total_mb: z.number().int(),
    max_pages: z.number().int(),
    finalize_grace_minutes: z.number().int(),
  }),
  attempts: z.object({ allowed: z.number().int(), used: z.number().int() }),
  enrolled: z.boolean(),
  can_start: z.boolean(),
  submissions: z.array(latestSchema),
});

export const answerFileSchema = z.object({
  public_id: publicIdSchema,
  display_order: z.number().int(),
  original_name: z.string(),
  mime: z.string(),
  size_bytes: z.number().int(),
  page_count: z.number().int().nullable(),
  status: z.enum(["pending", "ready", "rejected", "deleted"]),
  scan_status: z.string(),
  rejection_code: z.string().nullable(),
  usable: z.boolean(),
  uploaded_at: isoDateTime.nullable(),
});

export const submissionSchema = z.object({
  public_id: publicIdSchema,
  exam: z.object({ public_id: publicIdSchema, title: z.string(), status: examStatusSchema }),
  attempt_no: z.number().int(),
  status: submissionStatusSchema,
  phase: submissionPhaseSchema,
  lock_version: z.number().int().min(1),
  submitted_at: isoDateTime.nullable(),
  submitted_in_grace: z.boolean(),
  file_count: z.number().int(),
  page_count: z.number().int().nullable(),
  total_bytes: z.number().int(),
  manifest_hash: z.string().nullable(),
  files: z.array(answerFileSchema),
  schedule: windowSchema,
  created_at: isoDateTime.nullable(),
  already_submitted: z.boolean().optional(),
});

export const studentIdentitySchema = z.object({
  public_id: publicIdSchema,
  student_code: z.string(),
  display_name: z.string().nullable(),
});

export const staffSubmissionSchema = submissionSchema.extend({
  student: studentIdentitySchema,
  exam_version_no: z.number().int().nullable(),
  marking_scheme: publicIdSchema.nullable(),
  rubric_hash: z.string().nullable(),
  pages: z.array(
    z.object({
      page_number: z.number().int(),
      file_public_id: publicIdSchema.nullable(),
      source_page_number: z.number().int(),
    }),
  ),
});

export const submissionHistoryItemSchema = z.object({
  public_id: publicIdSchema,
  exam: z.object({ public_id: publicIdSchema, title: z.string() }),
  attempt_no: z.number().int(),
  status: submissionStatusSchema,
  submitted_at: isoDateTime.nullable(),
  created_at: isoDateTime.nullable(),
});

export const rosterRowSchema = z.object({
  student: studentIdentitySchema,
  enrolled: z.boolean(),
  state: z.union([submissionStatusSchema, z.enum(["in_progress", "not_started"])]),
  attempts_allowed: z.number().int(),
  attempts_used: z.number().int(),
  latest: z
    .object({
      public_id: publicIdSchema,
      attempt_no: z.number().int(),
      status: submissionStatusSchema,
      submitted_at: isoDateTime.nullable(),
      submitted_in_grace: z.boolean(),
      file_count: z.number().int(),
      page_count: z.number().int().nullable(),
    })
    .nullable(),
  draft_files: z
    .object({ total: z.number().int(), pending: z.number().int(), rejected: z.number().int() })
    .nullable(),
});

export const rosterMetaSchema = z.object({
  counts: z.object({
    enrolled: z.number().int(),
    submitted: z.number().int(),
    outstanding: z.number().int(),
    in_progress: z.number().int(),
  }),
  exam: windowSchema.extend({
    public_id: publicIdSchema,
    title: z.string(),
    status: examStatusSchema,
  }),
});
