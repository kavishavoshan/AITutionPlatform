import { describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/api-error";
import { applyServerErrors } from "@/lib/validation/server-errors";

interface TestForm {
  email: string;
  name: string;
}

describe("Server form errors", () => {
  it("maps recognized validation fields", () => {
    const setError = vi.fn();

    const error = new ApiError("Invalid data", {
      code: "VALIDATION_ERROR",
      status: 422,
      fields: { email: ["Email is required."] },
    });

    expect(applyServerErrors<TestForm>(error, setError, ["email", "name"])).toBe(true);

    expect(setError).toHaveBeenCalledWith("email", {
      type: "server",
      message: "Email is required.",
    });
  });

  it("maps unknown fields to a general form error", () => {
    const setError = vi.fn();

    const error = new ApiError("Invalid data", {
      code: "VALIDATION_ERROR",
      status: 422,
      fields: { unknown: ["Invalid field."] },
    });

    applyServerErrors<TestForm>(error, setError, ["email"]);

    expect(setError).toHaveBeenCalledWith(
      "root.server",
      expect.objectContaining({ type: "server" }),
    );
  });

  it("does not map unrelated errors to form fields", () => {
    const setError = vi.fn();

    expect(applyServerErrors<TestForm>(new Error("Network failure"), setError, ["email"])).toBe(
      false,
    );

    expect(setError).not.toHaveBeenCalled();
  });
});
