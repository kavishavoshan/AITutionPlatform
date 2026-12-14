import { apiClient } from "@/lib/api-client";
import { parseApiResponse } from "@/lib/api/parse-response";
import { healthDataSchema } from "@/lib/api/schemas";

export async function getApiHealth(signal?: AbortSignal) {
  const response = await apiClient.get<unknown>("/health", { signal });

  return parseApiResponse(response.data, healthDataSchema);
}
