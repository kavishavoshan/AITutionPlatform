import type { Locale } from "./locales";
import { en, type TranslationKey } from "./messages/en";
import { si } from "./messages/si";

const dictionaries = { en, si };

export type TranslationParams = Record<string, string | number>;

export function translate(
  locale: Locale,
  key: TranslationKey,
  params: TranslationParams = {},
): string {
  const message = dictionaries[locale][key];

  return message.replace(/\{([a-zA-Z0-9_]+)\}/g, (placeholder, name: string) =>
    Object.prototype.hasOwnProperty.call(params, name) ? String(params[name]) : placeholder,
  );
}

export function isTranslationKey(value: unknown): value is TranslationKey {
  return typeof value === "string" && Object.prototype.hasOwnProperty.call(en, value);
}
