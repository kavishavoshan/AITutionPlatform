import { z } from "zod";

import { API_ERROR_CODES } from "@/constants/api-errors";
import { ApiError } from "@/lib/api/api-error";
import { apiSuccessResponseSchema, paginationMetaSchema, requestIdSchema } from "@/lib/api/schemas";

export function parseApiResponse<T extends z.ZodType>(response: unknown, dataSchema: T) {
  const parsed = apiSuccessResponseSchema(dataSchema).safeParse(response);

  if (!parsed.success) {
    const correlation = z
      .object({
        request_id: requestIdSchema,
      })
      .safeParse(response);

    throw new ApiError("The server returned an invalid response.", {
      code: API_ERROR_CODES.INVALID_RESPONSE,
      requestId: correlation.success ? correlation.data.request_id : null,
    });
  }

  return parsed.data;
}

const paginatedMetaSchema = z.object({ pagination: paginationMetaSchema });

/**
 * Validates a paginated success envelope: data must be an array of items and
 * meta.pagination must match the standard pagination contract.
 */
export function parsePaginatedApiResponse<T extends z.ZodType>(response: unknown, itemSchema: T) {
  const parsed = parseApiResponse(response, z.array(itemSchema));
  const meta = paginatedMetaSchema.safeParse(parsed.meta);

  if (!meta.success) {
    throw new ApiError("The server returned an invalid response.", {
      code: API_ERROR_CODES.INVALID_RESPONSE,
      requestId: parsed.request_id,
    });
  }

  return { items: parsed.data, pagination: meta.data.pagination, requestId: parsed.request_id };
}
