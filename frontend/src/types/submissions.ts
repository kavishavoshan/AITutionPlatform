import type { z } from "zod";

import type {
  answerFileSchema,
  rosterMetaSchema,
  rosterRowSchema,
  staffSubmissionSchema,
  studentExamDetailSchema,
  studentExamSummarySchema,
  submissionHistoryItemSchema,
  submissionSchema,
} from "@/lib/submissions/schemas";

export type StudentExamSummary = z.infer<typeof studentExamSummarySchema>;
export type StudentExamDetail = z.infer<typeof studentExamDetailSchema>;
export type AnswerFile = z.infer<typeof answerFileSchema>;
export type Submission = z.infer<typeof submissionSchema>;
export type StaffSubmission = z.infer<typeof staffSubmissionSchema>;
export type SubmissionHistoryItem = z.infer<typeof submissionHistoryItemSchema>;
export type RosterRow = z.infer<typeof rosterRowSchema>;
export type RosterMeta = z.infer<typeof rosterMetaSchema>;

export interface StudentExamFilters {
  search: string;
  availability: "all" | "upcoming" | "open" | "closed";
  page: number;
}

export interface RosterFilters {
  search: string;
  status: "all" | "submitted" | "outstanding" | "in_progress";
  page: number;
}
