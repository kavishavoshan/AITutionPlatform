import { describe, expect, it } from "vitest";

import { paginationParamsSchema } from "@/lib/validation/pagination";

describe("Pagination validation", () => {
  it("provides default pagination values", () => {
    expect(paginationParamsSchema.parse({})).toEqual({
      page: 1,
      per_page: 20,
    });
  });

  it("accepts numeric query parameters", () => {
    expect(
      paginationParamsSchema.parse({
        page: "2",
        per_page: "50",
      }),
    ).toEqual({
      page: 2,
      per_page: 50,
    });
  });

  it("rejects page zero", () => {
    expect(paginationParamsSchema.safeParse({ page: 0 }).success).toBe(false);
  });

  it("rejects excessive page sizes", () => {
    expect(
      paginationParamsSchema.safeParse({
        per_page: 101,
      }).success,
    ).toBe(false);
  });

  it("rejects fractional page numbers", () => {
    expect(
      paginationParamsSchema.safeParse({
        page: 1.5,
      }).success,
    ).toBe(false);
  });
});
