import { z } from "zod";

import { API_ERROR_CODES } from "@/constants/api-errors";
import { ApiError } from "@/lib/api/api-error";
import { apiSuccessResponseSchema, requestIdSchema } from "@/lib/api/schemas";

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
