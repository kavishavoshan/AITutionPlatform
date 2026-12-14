import { env } from "@/config/env";

export function resolveBackendUrl(apiUrl: string, backendUrl?: string): string {
  const url = backendUrl ?? new URL(apiUrl).origin;

  return url.replace(/\/+$/, "");
}

export const appConfig = {
  name: env.NEXT_PUBLIC_APP_NAME,
  url: env.NEXT_PUBLIC_APP_URL,
  apiUrl: env.NEXT_PUBLIC_API_URL,
  backendUrl: resolveBackendUrl(env.NEXT_PUBLIC_API_URL, env.NEXT_PUBLIC_BACKEND_URL),
  locale: "en",
  supportedLocales: ["en", "si"],
  timezone: "Asia/Colombo",
  currency: "LKR",
} as const;
