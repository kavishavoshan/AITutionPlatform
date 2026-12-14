"use client";

import { Languages } from "lucide-react";

import { Button } from "@/components/ui/button";
import { useLocale } from "@/providers/locale-provider";
import { LOCALE_LABELS, SUPPORTED_LOCALES } from "@/lib/i18n/locales";

export function LanguageSwitcher() {
  const { locale, setLocale, t } = useLocale();

  return (
    <div
      role="group"
      aria-label={t("common.language")}
      className="flex flex-wrap items-center gap-1"
    >
      <Languages aria-hidden="true" className="mr-1 size-4 text-muted-foreground" />

      {SUPPORTED_LOCALES.map((language) => (
        <Button
          key={language}
          type="button"
          size="sm"
          variant={locale === language ? "default" : "outline"}
          aria-pressed={locale === language}
          lang={language}
          onClick={() => setLocale(language)}
        >
          {LOCALE_LABELS[language]}
        </Button>
      ))}
    </div>
  );
}
