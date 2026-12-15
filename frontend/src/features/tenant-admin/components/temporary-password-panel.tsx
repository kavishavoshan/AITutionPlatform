"use client";

import { useState } from "react";
import { Check, Copy, KeyRound } from "lucide-react";

import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { useLocale } from "@/providers/locale-provider";

/**
 * Shows a one-time temporary password. The value lives only in the owning
 * component's state; it is never written to storage, the URL or the query
 * cache, and disappears when the dialog closes.
 */
export function TemporaryPasswordPanel({
  title,
  password,
  notice,
}: {
  title: string;
  password: string;
  notice?: string;
}) {
  const { t } = useLocale();
  const [copied, setCopied] = useState(false);

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(password);
      setCopied(true);
    } catch {
      setCopied(false);
    }
  };

  return (
    <div className="space-y-4">
      <Alert>
        <KeyRound aria-hidden="true" />
        <AlertTitle>{title}</AlertTitle>
        <AlertDescription>
          {notice ?? t("tenantUsers.create.temporaryPasswordNotice")}
        </AlertDescription>
      </Alert>
      <div className="space-y-1">
        <p className="text-sm font-medium">{t("tenantUsers.create.temporaryPassword")}</p>
        <div className="flex items-center gap-2">
          <code
            data-testid="temporary-password"
            className="flex-1 rounded-md border bg-muted px-3 py-2 font-mono text-sm break-all select-all"
          >
            {password}
          </code>
          <Button
            type="button"
            variant="outline"
            size="icon"
            onClick={copy}
            aria-label={t("tenantUsers.create.copy")}
          >
            {copied ? <Check aria-hidden="true" /> : <Copy aria-hidden="true" />}
          </Button>
        </div>
        <p aria-live="polite" className="text-xs text-muted-foreground">
          {copied ? t("tenantUsers.create.copied") : t("tenantUsers.create.shownOnce")}
        </p>
      </div>
    </div>
  );
}
