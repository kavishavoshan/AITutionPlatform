import type { z } from "zod";

import type {
  aiBudgetFormSchema,
  aiSettingsSchema,
  createExamFormSchema,
  examDetailSchema,
  examDetailsFormSchema,
  examFileSchema,
  examQuestionSchema,
  examSummarySchema,
  extractionSchema,
  modelAnswerSchema,
  questionsFormSchema,
  schemeDetailSchema,
  schemeSummarySchema,
} from "@/lib/exams/schemas";

export type ExamSummary = z.infer<typeof examSummarySchema>;
export type ExamDetail = z.infer<typeof examDetailSchema>;
export type ExamQuestion = z.infer<typeof examQuestionSchema>;
export type ExamFile = z.infer<typeof examFileSchema>;
export type FilePurpose = ExamFile["purpose"];
export type ExamStatus = ExamSummary["status"];
export type SchemeSummary = z.infer<typeof schemeSummarySchema>;
export type SchemeDetail = z.infer<typeof schemeDetailSchema>;
export type ModelAnswer = z.infer<typeof modelAnswerSchema>;
export type Extraction = z.infer<typeof extractionSchema>;
export type CreateExamFormValues = z.input<typeof createExamFormSchema>;
export type CreateExamInput = z.output<typeof createExamFormSchema>;
export type ExamDetailsFormValues = z.input<typeof examDetailsFormSchema>;
export type QuestionsFormValues = z.input<typeof questionsFormSchema>;
export type QuestionsInput = z.output<typeof questionsFormSchema>;
export type AiSettings = z.infer<typeof aiSettingsSchema>;
export type AiBudgetFormValues = z.input<typeof aiBudgetFormSchema>;
export type ExamTransition = "mark-ready" | "publish" | "close" | "archive" | "revise";

export interface ExamListFilters {
  search: string;
  status: "all" | ExamStatus;
  page: number;
}

/** Editable answer state in the marking scheme editor. */
export interface AnswerDraft {
  question_id: string;
  canonical_answer: string;
  accepted_alternatives: string[];
  allowed_marks: string[];
  required_concepts: string[];
  semantic_instructions: string;
  incorrect_guidance: string;
  explanation: string;
  tutor_notes: string;
  criteria: {
    code: string;
    description: string;
    maximum_marks: string;
    required_concepts: string[];
  }[];
}
