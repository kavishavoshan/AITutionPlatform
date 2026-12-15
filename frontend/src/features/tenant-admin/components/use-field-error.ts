"use client";

import { isTranslationKey } from "@/lib/i18n/translate";
import { useLocale } from "@/providers/locale-provider";

/** Translates validation messages that are translation keys. */
export function useFieldError() {
  const { t } = useLocale();

  return (message: string | undefined): string | null =>
    message ? (isTranslationKey(message) ? t(message) : message) : null;
}
