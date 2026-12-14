export const SUPPORTED_LOCALES = ["en", "si"] as const;

export type Locale = (typeof SUPPORTED_LOCALES)[number];

export const DEFAULT_LOCALE: Locale = "en";

export const LOCALE_STORAGE_KEY = "ai-tuition-locale";

export const LOCALE_LABELS: Record<Locale, string> = {
  en: "English",
  si: "සිංහල",
};

export function isSupportedLocale(value: unknown): value is Locale {
  return value === "en" || value === "si";
}
