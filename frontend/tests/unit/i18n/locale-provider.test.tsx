import { act, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it } from "vitest";

import { LanguageSwitcher } from "@/components/common/language-switcher";
import { LocaleProvider, useLocale } from "@/providers/locale-provider";
import { LOCALE_STORAGE_KEY } from "@/lib/i18n/locales";

function TestContent() {
  const { t } = useLocale();

  return (
    <>
      <LanguageSwitcher />
      <p>{t("marking.correct")}</p>
    </>
  );
}

function renderLocale() {
  return render(
    <LocaleProvider>
      <TestContent />
    </LocaleProvider>,
  );
}

describe("Locale provider", () => {
  beforeEach(() => {
    window.localStorage.clear();

    window.dispatchEvent(
      new StorageEvent("storage", {
        key: LOCALE_STORAGE_KEY,
      }),
    );
  });

  it("defaults to English", () => {
    renderLocale();

    expect(screen.getByText("Correct")).toBeInTheDocument();
    expect(document.documentElement.lang).toBe("en");
  });

  it("switches to Sinhala and persists the preference", async () => {
    const user = userEvent.setup();

    renderLocale();

    await user.click(screen.getByRole("button", { name: "සිංහල" }));

    expect(screen.getByText("නිවැරදි")).toBeInTheDocument();

    expect(window.localStorage.getItem(LOCALE_STORAGE_KEY)).toBe("si");

    expect(document.documentElement.lang).toBe("si");
  });

  it("restores a saved language preference", () => {
    window.localStorage.setItem(LOCALE_STORAGE_KEY, "si");

    renderLocale();

    expect(screen.getByText("නිවැරදි")).toBeInTheDocument();
  });

  it("responds to language changes from another tab", () => {
    renderLocale();

    act(() => {
      window.localStorage.setItem(LOCALE_STORAGE_KEY, "si");

      window.dispatchEvent(
        new StorageEvent("storage", {
          key: LOCALE_STORAGE_KEY,
          newValue: "si",
        }),
      );
    });

    expect(screen.getByText("නිවැරදි")).toBeInTheDocument();
  });
});
