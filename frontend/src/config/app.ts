import { env } from "@/config/env";

export const appConfig = {
  name: env.NEXT_PUBLIC_APP_NAME,
  url: env.NEXT_PUBLIC_APP_URL,
  apiUrl: env.NEXT_PUBLIC_API_URL,
  locale: "en",
  supportedLocales: ["en", "si"],
  timezone: "Asia/Colombo",
  currency: "LKR",
} as const;
