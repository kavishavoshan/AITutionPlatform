import { describe, expect, it } from "vitest";

import { queryKeys } from "@/lib/query-keys";

describe("Query key conventions", () => {
  it("creates a stable health query key", () => {
    expect(queryKeys.system.health()).toEqual(["system", "health"]);
  });

  it("separates tenant caches", () => {
    expect(queryKeys.tenantResourceList("tenant-a", "students")).not.toEqual(
      queryKeys.tenantResourceList("tenant-b", "students"),
    );
  });

  it("separates paginated requests", () => {
    expect(
      queryKeys.tenantResourceList("tenant-a", "students", {
        page: 1,
      }),
    ).not.toEqual(
      queryKeys.tenantResourceList("tenant-a", "students", {
        page: 2,
      }),
    );
  });

  it("separates individual resources", () => {
    expect(queryKeys.tenantResourceDetail("tenant-a", "students", "1")).not.toEqual(
      queryKeys.tenantResourceDetail("tenant-a", "students", "2"),
    );
  });
});
