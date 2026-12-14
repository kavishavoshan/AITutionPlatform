"use client";

import { CircleAlert } from "lucide-react";

import { Alert, AlertDescription } from "@/components/ui/alert";
import { getTenantAdminErrorMessage } from "@/lib/tenant-admin/error-messages";
import { useLocale } from "@/providers/locale-provider";

/** Inline, localized error for a failed administrative mutation. */
export function MutationError({ error }: { error: unknown }) {
  const { t } = useLocale();

  if (!error) {
    return null;
  }

  const message = getTenantAdminErrorMessage(error);

  return (
    <Alert variant="destructive">
      <CircleAlert aria-hidden="true" />
      <AlertDescription>
        <p>{t(message.key, message.params)}</p>
        {message.requestId && (
          <p className="font-mono text-xs break-all">
            {t("common.requestId")}: {message.requestId}
          </p>
        )}
      </AlertDescription>
    </Alert>
  );
}
