import { z } from "zod";

export const requestIdSchema = z.string().regex(/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/);

export const apiErrorResponseSchema = z.object({
  success: z.literal(false),
  message: z.string(),
  data: z.null(),
  meta: z.null(),
  errors: z.object({
    code: z.string().min(1),
    fields: z.record(z.string(), z.array(z.string())).nullable(),
  }),
  request_id: requestIdSchema,
});

export function apiSuccessResponseSchema<T extends z.ZodType>(dataSchema: T) {
  return z.object({
    success: z.literal(true),
    message: z.string(),
    data: dataSchema,
    meta: z.record(z.string(), z.unknown()).nullable(),
    errors: z.null(),
    request_id: requestIdSchema,
  });
}

export const paginationMetaSchema = z.object({
  current_page: z.number().int().min(1),
  per_page: z.number().int().min(1).max(100),
  total: z.number().int().min(0),
  last_page: z.number().int().min(1),
  from: z.number().int().min(1).nullable(),
  to: z.number().int().min(1).nullable(),
  has_more_pages: z.boolean(),
});

export const healthDataSchema = z.object({
  status: z.literal("healthy"),
  service: z.literal("ai-tuition-api"),
  api_version: z.literal("v1"),
  timestamp: z.iso.datetime({ offset: true }),
});
