import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { DataPagination } from "@/components/common/pagination/data-pagination";
import { LocaleProvider } from "@/providers/locale-provider";
import { LOCALE_STORAGE_KEY } from "@/lib/i18n/locales";
import type { PaginationMeta } from "@/types/api";

const pagination: PaginationMeta = {
  current_page: 1,
  per_page: 20,
  total: 170,
  last_page: 9,
  from: 1,
  to: 20,
  has_more_pages: true,
};

describe("Data pagination", () => {
  beforeEach(() => {
    window.localStorage.clear();

    window.dispatchEvent(
      new StorageEvent("storage", {
        key: LOCALE_STORAGE_KEY,
      }),
    );
  });

  it("displays the current record range", () => {
    render(
      <LocaleProvider>
        <DataPagination pagination={pagination} onPageChange={vi.fn()} />
      </LocaleProvider>,
    );

    expect(screen.getByText("Showing 1-20 of 170 records")).toBeInTheDocument();
  });

  it("disables previous navigation on the first page", () => {
    render(
      <LocaleProvider>
        <DataPagination pagination={pagination} onPageChange={vi.fn()} />
      </LocaleProvider>,
    );

    expect(screen.getByRole("button", { name: "Previous page" })).toBeDisabled();
  });

  it("requests the next page", async () => {
    const user = userEvent.setup();
    const onPageChange = vi.fn();

    render(
      <LocaleProvider>
        <DataPagination pagination={pagination} onPageChange={onPageChange} />
      </LocaleProvider>,
    );

    await user.click(screen.getByRole("button", { name: "Next page" }));

    expect(onPageChange).toHaveBeenCalledWith(2);
  });

  it("disables navigation when loading", () => {
    render(
      <LocaleProvider>
        <DataPagination pagination={pagination} onPageChange={vi.fn()} disabled />
      </LocaleProvider>,
    );

    expect(screen.getByRole("button", { name: "Next page" })).toBeDisabled();
  });

  it("disables next navigation on the final page", () => {
    render(
      <LocaleProvider>
        <DataPagination
          pagination={{
            ...pagination,
            current_page: 9,
            from: 161,
            to: 170,
            has_more_pages: false,
          }}
          onPageChange={vi.fn()}
        />
      </LocaleProvider>,
    );

    expect(screen.getByRole("button", { name: "Next page" })).toBeDisabled();
  });
});
