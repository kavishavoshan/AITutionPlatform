import { describe, expect, it } from "vitest";

import { en } from "@/lib/i18n/messages/en";
import { si } from "@/lib/i18n/messages/si";
import { translate } from "@/lib/i18n/translate";
import { isSupportedLocale } from "@/lib/i18n/locales";

describe("Localization", () => {
  it("supports English and Sinhala", () => {
    expect(isSupportedLocale("en")).toBe(true);
    expect(isSupportedLocale("si")).toBe(true);
  });

  it("rejects unsupported locales", () => {
    expect(isSupportedLocale("fr")).toBe(false);
    expect(isSupportedLocale(null)).toBe(false);
  });

  it("contains matching translation keys", () => {
    expect(Object.keys(si).sort()).toEqual(Object.keys(en).sort());
  });

  it("translates English messages", () => {
    expect(translate("en", "marking.correct")).toBe("Correct");
  });

  it("translates Sinhala messages", () => {
    expect(translate("si", "marking.correct")).toBe("නිවැරදි");
  });

  it("interpolates translation parameters", () => {
    expect(
      translate("en", "pagination.page", {
        page: 2,
        total: 9,
      }),
    ).toBe("Page 2 of 9");
  });

  it("preserves missing placeholders", () => {
    expect(translate("en", "pagination.page", { page: 2 })).toBe("Page 2 of {total}");
  });
});
