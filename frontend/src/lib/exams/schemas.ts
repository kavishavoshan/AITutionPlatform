import { z } from "zod";

import { classSummarySchema } from "@/lib/academics/schemas";
import { publicIdSchema } from "@/lib/auth/schemas";
import { isMark, isPositiveMark } from "@/lib/marks";

/*
 * AIT-023 to AIT-025 response and form schemas. Responses are validated
 * before use; unexpected shapes are rejected.
 */

const isoDateTime = z.iso.datetime({ offset: true });
const markString = z.string().refine(isMark);

export const examStatusSchema = z.enum(["draft", "ready", "published", "closed", "archived"]);

export const filePurposeSchema = z.enum(["question_paper", "model_answer", "reference"]);

const scheduleFields = {
  timezone: z.string(),
  opens_at: isoDateTime.nullable(),
  closes_at: isoDateTime.nullable(),
  opens_at_local: z.string().nullable(),
  closes_at_local: z.string().nullable(),
};

export const examSummarySchema = z.object({
  public_id: publicIdSchema,
  title: z.string(),
  status: examStatusSchema,
  class: classSummarySchema,
  version_no: z.number().int().nullable(),
  maximum_marks: markString.nullable(),
  ...scheduleFields,
  created_at: isoDateTime.nullable(),
});

export const examQuestionSchema = z.object({
  public_id: publicIdSchema,
  question_code: z.string(),
  display_order: z.number().int(),
  question_text: z.string().nullable(),
  instructions: z.string().nullable(),
  maximum_marks: markString,
});

export const examFileSchema = z.object({
  public_id: publicIdSchema,
  purpose: filePurposeSchema,
  original_name: z.string(),
  mime: z.enum(["application/pdf", "image/jpeg", "image/png", "image/webp"]),
  size_bytes: z.number().int().positive(),
  page_count: z.number().int().nullable(),
  sha256: z.string().regex(/^[0-9a-f]{64}$/),
  /** pending: being inspected and scanned; only "ready" files can be opened or used. */
  status: z.enum(["pending", "ready", "rejected"]),
  validation_status: z.enum(["pending", "passed", "rejected", "failed"]),
  /** "not_scanned" is a development bypass and is never shown as scanned. */
  scan_status: z.enum(["pending", "clean", "infected", "failed", "not_scanned"]),
  scanner: z.string().nullable(),
  rejection_code: z.string().nullable(),
  /** Server decision: ready and scanned (or the development bypass in development only). */
  usable: z.boolean(),
  inspected_at: isoDateTime.nullable(),
  uploaded_at: isoDateTime.nullable(),
});

export const readinessCheckSchema = z.object({
  code: z.string(),
  passed: z.boolean(),
  message: z.string(),
});

export const examDetailSchema = examSummarySchema.extend({
  description: z.string().nullable(),
  ready_at: isoDateTime.nullable(),
  published_at: isoDateTime.nullable(),
  closed_at: isoDateTime.nullable(),
  archived_at: isoDateTime.nullable(),
  current_version: z.object({
    public_id: publicIdSchema,
    version_no: z.number().int(),
    instructions: z.string().nullable(),
    maximum_marks: markString,
    question_total: markString,
    frozen_at: isoDateTime.nullable(),
    editable: z.boolean(),
    questions: z.array(examQuestionSchema),
    files: z.array(examFileSchema),
    selected_marking_scheme: publicIdSchema.nullable(),
  }),
  versions: z.array(
    z.object({
      public_id: publicIdSchema,
      version_no: z.number().int(),
      frozen_at: isoDateTime.nullable(),
      current: z.boolean(),
    }),
  ),
  readiness: z.array(readinessCheckSchema),
});

export const schemeStatusSchema = z.enum(["draft", "approved", "retired"]);

export const schemeSummarySchema = z.object({
  public_id: publicIdSchema,
  version_no: z.number().int(),
  exam_version_no: z.number().int(),
  exam_version_current: z.boolean(),
  status: schemeStatusSchema,
  source: z.enum(["manual", "ai_extraction", "copy"]),
  /** Provider of AI suggestions; "fake" is the non-AI test provider. */
  ai_provider: z.string().nullable(),
  selected: z.boolean(),
  lock_version: z.number().int().min(1),
  approved_at: isoDateTime.nullable(),
  content_hash: z.string().nullable(),
  created_at: isoDateTime.nullable(),
});

export const criterionSchema = z.object({
  code: z.string(),
  description: z.string(),
  maximum_marks: markString,
  required_concepts: z.array(z.string()),
});

export const modelAnswerSchema = z.object({
  canonical_answer: z.string(),
  accepted_alternatives: z.array(z.string()),
  allowed_marks: z.array(markString),
  required_concepts: z.array(z.string()),
  semantic_instructions: z.string().nullable(),
  incorrect_guidance: z.string().nullable(),
  explanation: z.string().nullable(),
  tutor_notes: z.string().nullable(),
  ai_suggested: z.boolean(),
  ai_flags: z.array(z.string()),
  criteria: z.array(criterionSchema),
});

export const schemeIssueSchema = z.object({
  question_code: z.string().nullable(),
  field: z.string(),
  code: z.string(),
  message: z.string(),
});

export const schemeDetailSchema = schemeSummarySchema.extend({
  editable: z.boolean(),
  exam_maximum_marks: markString,
  questions: z.array(
    z.object({ question: examQuestionSchema, answer: modelAnswerSchema.nullable() }),
  ),
  issues: z.array(schemeIssueSchema),
});

export const extractionSchema = z.object({
  public_id: publicIdSchema,
  status: z.enum(["pending", "running", "succeeded", "failed"]),
  exam_version: publicIdSchema.nullable(),
  marking_scheme: publicIdSchema.nullable(),
  provider: z.string(),
  is_test_provider: z.boolean(),
  model: z.string(),
  model_version: z.string().nullable(),
  prompt_version: z.string(),
  credential_source: z.string().nullable(),
  attempt_count: z.number().int(),
  max_attempts: z.number().int(),
  failure_code: z.string().nullable(),
  flags: z.array(
    z.object({ question_code: z.string().nullable(), code: z.string(), message: z.string() }),
  ),
  suggested_questions: z.number().int(),
  usage: z.object({
    input_tokens: z.number().int().nullable(),
    output_tokens: z.number().int().nullable(),
    total_tokens: z.number().int().nullable(),
    duration_ms: z.number().int().nullable(),
  }),
  requested_at: isoDateTime.nullable(),
  finished_at: isoDateTime.nullable(),
});

/* ------------------------------------------------------------------ */
/* Forms                                                               */
/* ------------------------------------------------------------------ */

const LOCAL_DATETIME = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/;

const optionalLocal = z
  .string()
  .refine((value) => value === "" || LOCAL_DATETIME.test(value), "exams.validation.dateInvalid");

const positiveMark = z.string().trim().refine(isPositiveMark, "exams.validation.markInvalid");

export const QUESTION_CODE_PATTERN = /^[0-9A-Za-z]{1,10}(\([0-9A-Za-z]{1,10}\)){0,3}$/;

const examFormBase = z.object({
  class_id: z.string().min(1, "exams.validation.classRequired"),
  title: z
    .string()
    .trim()
    .min(1, "exams.validation.titleRequired")
    .max(200, "exams.validation.titleTooLong"),
  description: z.string().trim().max(5000),
  instructions: z.string().trim().max(10000),
  maximum_marks: positiveMark,
  opens_at_local: optionalLocal,
  closes_at_local: optionalLocal,
});

const scheduleOrder = (value: { opens_at_local: string; closes_at_local: string }) =>
  value.opens_at_local === "" ||
  value.closes_at_local === "" ||
  value.closes_at_local > value.opens_at_local;

const scheduleIssue = { message: "exams.validation.closesBeforeOpens", path: ["closes_at_local"] };

export const createExamFormSchema = examFormBase.refine(scheduleOrder, scheduleIssue);

export const examDetailsFormSchema = examFormBase
  .omit({ class_id: true, maximum_marks: true, instructions: true })
  .refine(scheduleOrder, scheduleIssue);

export const questionRowSchema = z.object({
  public_id: z.string().nullable(),
  question_code: z
    .string()
    .trim()
    .min(1, "exams.validation.codeRequired")
    .regex(QUESTION_CODE_PATTERN, "exams.validation.codeInvalid"),
  question_text: z.string().trim().max(5000),
  instructions: z.string().trim().max(2000),
  maximum_marks: positiveMark,
});

export const questionsFormSchema = z
  .object({ questions: z.array(questionRowSchema).max(200) })
  .superRefine((value, context) => {
    const seen = new Set<string>();
    value.questions.forEach((question, index) => {
      const code = question.question_code.trim().toLowerCase();
      if (code !== "" && seen.has(code)) {
        context.addIssue({
          code: "custom",
          message: "exams.validation.codeDuplicate",
          path: ["questions", index, "question_code"],
        });
      }
      seen.add(code);
    });
  });

/* ------------------------------------------------------------------ */
/* Tenant AI settings (owner only)                                     */
/* ------------------------------------------------------------------ */

export const aiSettingsSchema = z.object({
  provider: z.literal("gemini"),
  billing_mode: z.string(),
  enabled: z.boolean(),
  model_code: z.string().nullable(),
  models: z.array(z.object({ code: z.string(), name: z.string() })),
  /** The key itself is never returned: only whether one is saved and its last four characters. */
  credential: z.object({
    configured: z.boolean(),
    hint: z.string().nullable(),
    added_at: isoDateTime.nullable(),
  }),
  budget: z.object({
    unit: z.string().nullable(),
    monthly_limit: z.string().nullable(),
    current_period: z
      .object({
        unit: z.string(),
        limit: z.string(),
        reserved: z.string(),
        consumed: z.string(),
        uncertain: z.string(),
        available: z.string(),
        period_start: z.string(),
        period_end: z.string(),
      })
      .nullable(),
  }),
  environment_provider: z.string(),
  availability: z.object({ available: z.boolean(), code: z.string().nullable() }),
  lock_version: z.number().int().min(1),
});

const budgetAmount = /^(0|[1-9][0-9]{0,11})(\.[0-9]{1,6})?$/;

export const aiBudgetFormSchema = z
  .object({
    enabled: z.boolean(),
    model_code: z.string(),
    budget_unit: z.enum(["", "TOKENS", "USD", "LKR"]),
    monthly_budget_limit: z.string().trim(),
  })
  .refine((value) => (value.budget_unit === "") === (value.monthly_budget_limit === ""), {
    path: ["monthly_budget_limit"],
    message: "ai.validation.budgetPair",
  })
  .refine(
    (value) => value.monthly_budget_limit === "" || budgetAmount.test(value.monthly_budget_limit),
    {
      path: ["monthly_budget_limit"],
      message: "ai.validation.amount",
    },
  );

export const aiCredentialFormSchema = z.object({
  api_key: z
    .string()
    .trim()
    .min(20, "ai.validation.key")
    .max(200, "ai.validation.key")
    .regex(/^[A-Za-z0-9._-]+$/, "ai.validation.key"),
});
