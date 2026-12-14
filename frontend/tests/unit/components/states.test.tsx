import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { LoadingState, ErrorState, EmptyState } from "@/components/common/states";

import { LocaleProvider } from "@/providers/locale-provider";
import { LOCALE_STORAGE_KEY } from "@/lib/i18n/locales";

describe("Reusable UI states", () => {
  beforeEach(() => {
    window.localStorage.clear();

    window.dispatchEvent(
      new StorageEvent("storage", {
        key: LOCALE_STORAGE_KEY,
      }),
    );
  });

  it("renders an accessible loading state", () => {
    render(
      <LocaleProvider>
        <LoadingState />
      </LocaleProvider>,
    );

    expect(screen.getByRole("status")).toHaveTextContent("Loading information...");
  });

  it("supports custom loading messages", () => {
    render(
      <LocaleProvider>
        <LoadingState message="Processing examination..." />
      </LocaleProvider>,
    );

    expect(screen.getByRole("status")).toHaveTextContent("Processing examination...");
  });

  it("displays error correlation identifiers", () => {
    render(
      <LocaleProvider>
        <ErrorState requestId="TEST-REQUEST-ID" />
      </LocaleProvider>,
    );

    expect(screen.getByRole("alert")).toHaveTextContent("TEST-REQUEST-ID");
  });

  it("supports retry actions", async () => {
    const user = userEvent.setup();
    const retry = vi.fn();

    render(
      <LocaleProvider>
        <ErrorState onRetry={retry} />
      </LocaleProvider>,
    );

    await user.click(screen.getByRole("button", { name: "Try again" }));

    expect(retry).toHaveBeenCalledOnce();
  });

  it("renders an empty state", () => {
    render(
      <LocaleProvider>
        <EmptyState />
      </LocaleProvider>,
    );

    expect(screen.getByText("No records found")).toBeInTheDocument();
  });

  it("supports empty state actions", async () => {
    const user = userEvent.setup();
    const action = vi.fn();

    render(
      <LocaleProvider>
        <EmptyState actionLabel="Add student" onAction={action} />
      </LocaleProvider>,
    );

    await user.click(screen.getByRole("button", { name: "Add student" }));

    expect(action).toHaveBeenCalledOnce();
  });
});
