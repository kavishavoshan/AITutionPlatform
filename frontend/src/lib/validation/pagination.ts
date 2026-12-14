import { z } from "zod";

import { PAGINATION } from "@/constants/pagination";

export const paginationParamsSchema = z.object({
  page: z.coerce.number().int().min(1).default(PAGINATION.DEFAULT_PAGE),

  per_page: z.coerce
    .number()
    .int()
    .min(1)
    .max(PAGINATION.MAX_PAGE_SIZE)
    .default(PAGINATION.DEFAULT_PAGE_SIZE),
});

export type ValidatedPaginationParams = z.infer<typeof paginationParamsSchema>;
