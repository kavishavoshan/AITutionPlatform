import { describe, expect, it } from "vitest";

import { cn } from "@/lib/utils";

describe("cn utility", () => {
  it("combines class names", () => {
    expect(cn("flex", "items-center")).toBe("flex items-center");
  });

  it("ignores conditional false values", () => {
    expect(cn("flex", false, "gap-2")).toBe("flex gap-2");
  });

  it("resolves conflicting Tailwind classes", () => {
    expect(cn("p-2", "p-4")).toBe("p-4");
  });
});
