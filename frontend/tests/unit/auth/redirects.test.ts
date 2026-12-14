import { describe, expect, it } from "vitest";

import { buildLoginPath, parseSessionEndReason, sanitizeReturnTo } from "@/lib/auth/redirects";

describe("Safe return URL validation", () => {
  it.each([
    ["/t/alpha-tuition/tutor", "/t/alpha-tuition/tutor"],
    ["/t/alpha/tutor/students?page=2#top", "/t/alpha/tutor/students?page=2#top"],
    ["/workspaces", "/workspaces"],
    ["/platform-admin/../workspaces", "/workspaces"],
  ])("accepts internal path %s", (input, expected) => {
    expect(sanitizeReturnTo(input)).toBe(expected);
  });

  it.each([
    ["https://evil.example/phish"],
    ["http://localhost:3000/t/alpha"],
    ["//evil.example"],
    ["/\\evil.example"],
    ["\\\\evil.example"],
    ["javascript:alert(1)"],
    ["data:text/html,hi"],
    ["t/alpha"],
    [""],
    ["/%0d%0aSet-Cookie:x"],
    ["/\nevil"],
    ["/\t/evil.example"],
    ["/login"],
    ["/login?returnTo=/login"],
    ["/login/extra"],
    [`/${"a".repeat(2050)}`],
  ])("rejects unsafe value %s", (input) => {
    expect(sanitizeReturnTo(input)).toBeNull();
  });

  it("rejects non-string values", () => {
    expect(sanitizeReturnTo(null)).toBeNull();
    expect(sanitizeReturnTo(undefined)).toBeNull();
    expect(sanitizeReturnTo(["/t/alpha"])).toBeNull();
  });
});

describe("Login path builder", () => {
  it("encodes a safe return URL and reason", () => {
    expect(buildLoginPath({ returnTo: "/t/alpha/tutor?x=1", reason: "expired" })).toBe(
      "/login?returnTo=%2Ft%2Falpha%2Ftutor%3Fx%3D1&reason=expired",
    );
  });

  it("drops unsafe return URLs", () => {
    expect(buildLoginPath({ returnTo: "//evil.example" })).toBe("/login");
  });

  it("parses only known session end reasons", () => {
    expect(parseSessionEndReason("expired")).toBe("expired");
    expect(parseSessionEndReason("signed_out")).toBe("signed_out");
    expect(parseSessionEndReason("<script>")).toBeNull();
    expect(parseSessionEndReason(null)).toBeNull();
  });
});
