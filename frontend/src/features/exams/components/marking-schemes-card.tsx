"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useRef } from "react";
import { LoaderCircle, Plus, Sparkles } from "lucide-react";
import { useQueryClient } from "@tanstack/react-query";

import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { SectionCard } from "@/features/academics/components/student-detail-page";
import {
  useActiveTenant,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import { SchemeStatusBadge, useFormatInstant } from "@/features/exams/components/exam-badges";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import {
  useCreateScheme,
  useExtractions,
  useRequestExtraction,
  useSchemes,
} from "@/hooks/exams/use-exams";
import { queryKeys } from "@/lib/query-keys";
import { useLocale } from "@/providers/locale-provider";
import type { TranslationKey } from "@/lib/i18n/messages/en";
import type { ExamDetail } from "@/types/exams";

/** Failure codes with a dedicated explanation; others show the code. */
const EXTRACTION_FAILURES = [
  "AI_BUDGET_EXCEEDED",
  "AI_CREDENTIAL_MISSING",
  "AI_CONFIGURATION_CHANGED",
  "VERSION_CHANGED",
  "REQUESTER_NOT_AUTHORIZED",
  "STALE",
  "AI_TIMEOUT",
  "AI_QUOTA_EXHAUSTED",
  "AI_AUTHENTICATION",
] as const;

function extractionFailureKey(code: string | null): TranslationKey {
  return (EXTRACTION_FAILURES as readonly string[]).includes(code ?? "")
    ? (`schemes.extraction.failures.${code}` as TranslationKey)
    : "schemes.extraction.failedCode";
}

/**
 * Marking scheme history for the examination, draft creation and AI
 * extraction requests. AI output always lands in a draft that a tutor must
 * review and approve.
 */
export function MarkingSchemesCard({
  exam,
  schemeHref,
}: {
  exam: ExamDetail;
  schemeHref: (schemePublicId: string) => string;
}) {
  const { t } = useLocale();
  const router = useRouter();
  const client = useQueryClient();
  const tenantPublicId = useActiveTenant()?.tenant.public_id ?? "";
  const formatInstant = useFormatInstant();
  const canManage = useTenantPermission("marking_schemes.manage");
  const schemes = useSchemes(exam.public_id);
  const extractions = useExtractions(exam.public_id);
  const create = useCreateScheme(exam.public_id);
  const extract = useRequestExtraction(exam.public_id);
  const draftable = exam.status === "draft" && exam.current_version.frozen_at === null;
  const currentSchemes = (schemes.data ?? []).filter((scheme) => scheme.exam_version_current);
  const hasDraft = currentSchemes.some((scheme) => scheme.status === "draft");
  const approved = currentSchemes.find((scheme) => scheme.status === "approved");
  const latestExtraction = (extractions.data ?? []).find(
    (item) => item.exam_version === exam.current_version.public_id,
  );
  const running = latestExtraction?.status === "pending" || latestExtraction?.status === "running";
  const hasModelAnswer = exam.current_version.files.some((file) => file.purpose === "model_answer");
  const previousStatus = useRef(latestExtraction?.status);

  // When an extraction finishes, refresh the schemes so its draft appears.
  useEffect(() => {
    if (
      previousStatus.current !== latestExtraction?.status &&
      latestExtraction?.status === "succeeded"
    ) {
      // Only this tenant's marking scheme queries.
      void client.invalidateQueries({
        queryKey: queryKeys.tenantResource(tenantPublicId, "marking-schemes"),
      });
    }
    previousStatus.current = latestExtraction?.status;
  }, [client, latestExtraction?.status, tenantPublicId]);

  return (
    <SectionCard title={t("schemes.title")} description={t("schemes.hint")}>
      {canManage && draftable && (
        <div className="flex flex-wrap gap-2">
          <Button
            type="button"
            variant="outline"
            disabled={hasDraft || create.isPending}
            onClick={() =>
              create.mutate(approved?.public_id ?? null, {
                onSuccess: (scheme) => router.push(schemeHref(scheme.public_id)),
              })
            }
          >
            <Plus aria-hidden="true" />
            {approved ? t("schemes.newFromApproved") : t("schemes.newManual")}
          </Button>
          <Button
            type="button"
            variant="outline"
            disabled={
              hasDraft ||
              running ||
              extract.isPending ||
              !hasModelAnswer ||
              exam.current_version.questions.length === 0
            }
            onClick={() => extract.mutate(undefined)}
          >
            {running || extract.isPending ? (
              <LoaderCircle aria-hidden="true" className="animate-spin" />
            ) : (
              <Sparkles aria-hidden="true" />
            )}
            {t("schemes.extract")}
          </Button>
        </div>
      )}
      {canManage && draftable && hasDraft && (
        <p className="text-xs text-muted-foreground">{t("schemes.draftExists")}</p>
      )}
      <MutationError error={create.error ?? extract.error} />

      {latestExtraction && (
        <Alert variant={latestExtraction.status === "failed" ? "destructive" : "default"}>
          <Sparkles aria-hidden="true" />
          <AlertTitle className="flex flex-wrap items-center gap-2">
            {t(`schemes.extraction.${latestExtraction.status}`)}
            {latestExtraction.is_test_provider && (
              <Badge variant="secondary">{t("schemes.extraction.testProvider")}</Badge>
            )}
          </AlertTitle>
          <AlertDescription>
            {latestExtraction.status === "failed" && (
              <p>
                {t(extractionFailureKey(latestExtraction.failure_code), {
                  code: latestExtraction.failure_code ?? "—",
                })}
              </p>
            )}
            {latestExtraction.status === "succeeded" && (
              <p>
                {t("schemes.extraction.summary", {
                  count: latestExtraction.suggested_questions,
                  flags: latestExtraction.flags.length,
                })}
              </p>
            )}
            {latestExtraction.flags.length > 0 && (
              <ul
                className="mt-2 list-disc space-y-1 ps-5"
                aria-label={t("schemes.extraction.flags")}
              >
                {latestExtraction.flags.slice(0, 10).map((flag, index) => (
                  <li key={`${flag.code}-${index}`}>{flag.message}</li>
                ))}
              </ul>
            )}
            <p className="mt-2 text-xs">{t("schemes.extraction.notice")}</p>
          </AlertDescription>
        </Alert>
      )}

      {(schemes.data ?? []).length === 0 ? (
        <p className="text-sm text-muted-foreground">{t("schemes.none")}</p>
      ) : (
        <ul className="divide-y rounded-lg border" aria-label={t("schemes.history")}>
          {(schemes.data ?? []).map((scheme) => (
            <li
              key={scheme.public_id}
              className="flex flex-wrap items-center justify-between gap-2 p-3"
            >
              <div className="min-w-0">
                <Link
                  href={schemeHref(scheme.public_id)}
                  className="font-medium underline-offset-4 hover:underline"
                >
                  {t("schemes.versionLabel", {
                    version: scheme.version_no,
                    examVersion: scheme.exam_version_no,
                  })}
                </Link>
                <p className="text-xs text-muted-foreground">
                  {t(`schemes.source.${scheme.source}`)}
                  {scheme.ai_provider === "fake" && ` · ${t("schemes.extraction.testProvider")}`}
                  {scheme.approved_at &&
                    ` · ${t("schemes.approvedOn", { date: formatInstant(scheme.approved_at, exam.timezone) })}`}
                </p>
              </div>
              <div className="flex items-center gap-1">
                {scheme.selected && <Badge variant="secondary">{t("schemes.selected")}</Badge>}
                <SchemeStatusBadge status={scheme.status} />
              </div>
            </li>
          ))}
        </ul>
      )}
    </SectionCard>
  );
}
