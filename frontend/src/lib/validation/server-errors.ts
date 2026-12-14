import type { FieldValues, Path, UseFormSetError } from "react-hook-form";

import { ApiError } from "@/lib/api/api-error";

export function applyServerErrors<T extends FieldValues>(
  error: unknown,
  setError: UseFormSetError<T>,
  allowedFields: readonly Path<T>[],
): boolean {
  if (!(error instanceof ApiError) || !error.isValidationError || !error.fields) {
    return false;
  }

  let applied = false;
  let hasUnmappedErrors = false;

  for (const [field, messages] of Object.entries(error.fields)) {
    const allowedField = allowedFields.find((candidate) => candidate === field);

    if (!allowedField || !messages[0]) {
      hasUnmappedErrors = true;
      continue;
    }

    setError(allowedField, {
      type: "server",
      message: messages[0],
    });

    applied = true;
  }

  if (hasUnmappedErrors || !applied) {
    setError("root.server", {
      type: "server",
      message: "Please review the submitted information.",
    });

    applied = true;
  }

  return applied;
}
