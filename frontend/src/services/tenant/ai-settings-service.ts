import { apiClient } from "@/lib/api-client";
import { parseApiResponse } from "@/lib/api/parse-response";
import { aiSettingsSchema } from "@/lib/exams/schemas";
import type { AiSettings } from "@/types/exams";

function aiPath(tenantSlug: string, suffix = "") {
  return `/tenants/${encodeURIComponent(tenantSlug)}/ai-settings${suffix}`;
}

export async function getAiSettings(tenantSlug: string, signal?: AbortSignal): Promise<AiSettings> {
  const response = await apiClient.get<unknown>(aiPath(tenantSlug), { signal });
  return parseApiResponse(response.data, aiSettingsSchema).data;
}

export async function updateAiSettings(
  tenantSlug: string,
  input: {
    lock_version: number;
    enabled: boolean;
    model_code: string | null;
    budget_unit: string | null;
    monthly_budget_limit: string | null;
  },
): Promise<AiSettings> {
  const response = await apiClient.patch<unknown>(aiPath(tenantSlug), input);
  return parseApiResponse(response.data, aiSettingsSchema).data;
}

/** The key is sent once over the session and never read back. */
export async function replaceAiCredential(tenantSlug: string, apiKey: string): Promise<AiSettings> {
  const response = await apiClient.put<unknown>(aiPath(tenantSlug, "/credential"), {
    api_key: apiKey,
  });
  return parseApiResponse(response.data, aiSettingsSchema).data;
}

export async function removeAiCredential(tenantSlug: string): Promise<AiSettings> {
  const response = await apiClient.delete<unknown>(aiPath(tenantSlug, "/credential"));
  return parseApiResponse(response.data, aiSettingsSchema).data;
}
