"use client";

import { createContext, useContext, useEffect, useSyncExternalStore, type ReactNode } from "react";

import {
  DEFAULT_LOCALE,
  LOCALE_STORAGE_KEY,
  isSupportedLocale,
  type Locale,
} from "@/lib/i18n/locales";

import type { TranslationKey } from "@/lib/i18n/messages/en";

import { translate, type TranslationParams } from "@/lib/i18n/translate";

interface LocaleContextValue {
  locale: Locale;
  setLocale: (locale: Locale) => void;
  t: (key: TranslationKey, params?: TranslationParams) => string;
}

const LocaleContext = createContext<LocaleContextValue | null>(null);

const LOCALE_EVENT = "ai-tuition-locale-change";

let currentLocale: Locale | null = null;

function subscribe(callback: () => void) {
  const handleStorage = (event: StorageEvent) => {
    if (event.key === LOCALE_STORAGE_KEY || event.key === null) {
      currentLocale = null;
      callback();
    }
  };

  window.addEventListener("storage", handleStorage);
  window.addEventListener(LOCALE_EVENT, callback);

  return () => {
    window.removeEventListener("storage", handleStorage);
    window.removeEventListener(LOCALE_EVENT, callback);
  };
}

function getSnapshot(): Locale {
  if (currentLocale !== null) {
    return currentLocale;
  }

  try {
    const value = window.localStorage.getItem(LOCALE_STORAGE_KEY);

    return isSupportedLocale(value) ? value : DEFAULT_LOCALE;
  } catch {
    return DEFAULT_LOCALE;
  }
}

function getServerSnapshot(): Locale {
  return DEFAULT_LOCALE;
}

function updateLocale(locale: Locale) {
  if (!isSupportedLocale(locale)) {
    return;
  }

  currentLocale = locale;

  try {
    window.localStorage.setItem(LOCALE_STORAGE_KEY, locale);
  } catch {
    // Keep the language preference for this session.
  }

  window.dispatchEvent(new Event(LOCALE_EVENT));
}

export function LocaleProvider({ children }: { children: ReactNode }) {
  const locale = useSyncExternalStore(subscribe, getSnapshot, getServerSnapshot);

  useEffect(() => {
    document.documentElement.lang = locale;
  }, [locale]);

  return (
    <LocaleContext.Provider
      value={{
        locale,
        setLocale: updateLocale,
        t: (key, params) => translate(locale, key, params),
      }}
    >
      {children}
    </LocaleContext.Provider>
  );
}

export function useLocale() {
  const context = useContext(LocaleContext);

  if (!context) {
    throw new Error("useLocale must be used within LocaleProvider.");
  }

  return context;
}
