"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useEffect, useId, useState } from "react";
import { ArrowLeft, CheckCircle2, Download, FileUp, LoaderCircle, Upload } from "lucide-react";

import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import { SectionCard } from "@/features/academics/components/student-detail-page";
import {
  useActiveTenant,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import { AccessDeniedState } from "@/features/auth/components/auth-states";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { useExecuteStudentImport, usePreviewStudentImport } from "@/hooks/academics/use-academics";
import { ApiError } from "@/lib/api/api-error";
import { getTenantAdminErrorMessage } from "@/lib/tenant-admin/error-messages";
import { downloadFile, toCsv } from "@/lib/csv";
import { isTenantWorkspace, tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import { downloadImportTemplate } from "@/services/tenant/students-service";
import type { ImportPreview, ImportResult } from "@/types/academics";

/** Mirrors the backend limit (StudentCsv::MAX_BYTES); the server re-checks. */
export const MAX_IMPORT_BYTES = 512 * 1024;

/** Row errors returned when execution refuses a file (fields "rows.<row>.<field>"). */
export function importRowErrors(error: unknown): { row: number; field: string; message: string }[] {
  if (!(error instanceof ApiError) || !error.fields) {
    return [];
  }

  return Object.entries(error.fields)
    .flatMap(([key, messages]) => {
      const match = /^rows\.(\d+)\.(.+)$/.exec(key);
      return match
        ? messages.map((message) => ({ row: Number(match[1]), field: match[2] ?? "", message }))
        : [];
    })
    .sort((a, b) => a.row - b.row);
}

function newIdempotencyKey(): string {
  return crypto.randomUUID();
}

/**
 * Bulk student import: template, preview, confirmation and result.
 *
 * - The preview is informational; the server validates again on import.
 * - Import is all-or-nothing: any invalid row means nothing is created.
 * - One idempotency key per selected file, so retries and double clicks
 *   cannot create students twice.
 * - No temporary passwords are produced here; credentials are issued per
 *   student from the student page.
 */
export function StudentImportPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const params = useParams<{ workspace: string }>();
  const workspace = isTenantWorkspace(params.workspace) ? params.workspace : "owner";
  const inputId = useId();
  const canAdminister = useTenantPermission("academics.administer");
  const [file, setFile] = useState<File | null>(null);
  const [fileError, setFileError] = useState<string | null>(null);
  const [idempotencyKey, setIdempotencyKey] = useState<string>("");
  const [preview, setPreview] = useState<ImportPreview | null>(null);
  const [result, setResult] = useState<ImportResult | null>(null);
  const [templateError, setTemplateError] = useState(false);
  const previewMutation = usePreviewStudentImport();
  const executeMutation = useExecuteStudentImport();
  const { reset: resetPreview } = previewMutation;
  const { reset: resetExecute } = executeMutation;

  useEffect(
    () => () => {
      resetPreview();
      resetExecute();
    },
    [resetPreview, resetExecute],
  );

  if (!context) {
    return null;
  }

  // Tutors can open the students module but cannot import (backend enforced).
  if (!canAdminister) {
    return (
      <PageContainer>
        <AccessDeniedState />
      </PageContainer>
    );
  }

  const studentsHref = tenantWorkspacePath(context.tenant.slug, workspace, "students");

  const selectFile = (selected: File | null) => {
    setPreview(null);
    setResult(null);
    previewMutation.reset();
    executeMutation.reset();
    setFileError(null);

    if (selected && !selected.name.toLowerCase().endsWith(".csv")) {
      setFile(null);
      setFileError(t("students.import.errors.notCsv"));
      return;
    }

    if (selected && selected.size > MAX_IMPORT_BYTES) {
      setFile(null);
      setFileError(t("students.import.errors.tooLarge"));
      return;
    }

    setFile(selected);
    setIdempotencyKey(selected ? newIdempotencyKey() : "");
  };

  const runPreview = () => {
    if (!file) return;
    executeMutation.reset();
    previewMutation.mutate(file, { onSuccess: setPreview });
  };

  const runImport = () => {
    if (!file || !preview || preview.summary.invalid > 0) return;
    executeMutation.mutate({ file, idempotencyKey }, { onSuccess: setResult });
  };

  const downloadTemplate = async () => {
    setTemplateError(false);

    try {
      downloadFile(
        await downloadImportTemplate(context.tenant.slug),
        "student-import-template.csv",
      );
    } catch {
      setTemplateError(true);
    }
  };

  const downloadReport = () => {
    if (!preview) return;

    downloadFile(
      toCsv([
        ["row", "status", "student_code", "name", "email", "errors"],
        ...preview.rows.map((row) => [
          row.row,
          row.status,
          row.student_code ?? "",
          row.name ?? "",
          row.email ?? "",
          row.errors.map((error) => `${error.field}: ${error.message}`).join("; "),
        ]),
      ]),
      "student-import-report.csv",
    );
  };

  const back = (
    <Link href={studentsHref} className={buttonVariants({ variant: "outline" })}>
      <ArrowLeft aria-hidden="true" />
      {t("students.detail.back")}
    </Link>
  );

  if (result) {
    return (
      <PageContainer>
        <PageHeader title={t("students.import.title")} actions={back} />
        <Alert>
          <CheckCircle2 aria-hidden="true" />
          <AlertTitle>
            {t("students.import.result.title", { count: result.import.created_count })}
          </AlertTitle>
          <AlertDescription>
            <p>
              {t("students.import.result.summary", {
                total: result.import.total_rows,
                created: result.import.created_count,
                failed: result.import.failed_count,
              })}
            </p>
            {result.replayed && <p>{t("students.import.result.replayed")}</p>}
            <p>{t("students.import.result.credentialsNotice")}</p>
          </AlertDescription>
        </Alert>
        <SectionCard title={t("students.import.result.created")}>
          <ul className="max-h-96 divide-y overflow-y-auto rounded-lg border">
            {result.students.map((student) => (
              <li key={student.public_id} className="flex items-center justify-between gap-2 p-2">
                <Link
                  href={`${studentsHref}/${encodeURIComponent(student.public_id)}`}
                  className="underline-offset-4 hover:underline"
                >
                  {student.name}
                </Link>
                <span className="font-mono text-xs text-muted-foreground">
                  {student.student_code}
                </span>
              </li>
            ))}
          </ul>
          <Button type="button" variant="outline" onClick={() => selectFile(null)}>
            {t("students.import.another")}
          </Button>
        </SectionCard>
      </PageContainer>
    );
  }

  const executeError = executeMutation.error
    ? getTenantAdminErrorMessage(executeMutation.error)
    : null;
  const executeRowErrors = importRowErrors(executeMutation.error);

  return (
    <PageContainer>
      <PageHeader
        title={t("students.import.title")}
        description={t("students.import.subtitle")}
        actions={back}
      />

      <SectionCard title={t("students.import.step1")} description={t("students.import.step1Hint")}>
        <div className="flex flex-wrap items-end gap-3">
          <Button type="button" variant="outline" onClick={() => void downloadTemplate()}>
            <Download aria-hidden="true" />
            {t("students.import.template")}
          </Button>
          {templateError && (
            <p role="alert" className="text-sm text-destructive">
              {t("students.import.errors.template")}
            </p>
          )}
        </div>
        <ul className="list-disc space-y-1 ps-5 text-sm text-muted-foreground">
          <li>{t("students.import.rules.required")}</li>
          <li>{t("students.import.rules.codes")}</li>
          <li>{t("students.import.rules.limits")}</li>
          <li>{t("students.import.rules.allOrNothing")}</li>
        </ul>
        <div className="space-y-2">
          <Label htmlFor={inputId}>{t("students.import.file")}</Label>
          <Input
            id={inputId}
            type="file"
            accept=".csv,text/csv"
            aria-invalid={fileError ? true : undefined}
            onChange={(event) => selectFile(event.target.files?.[0] ?? null)}
          />
          {fileError && (
            <p role="alert" className="text-sm text-destructive">
              {fileError}
            </p>
          )}
        </div>
        <Button type="button" disabled={!file || previewMutation.isPending} onClick={runPreview}>
          {previewMutation.isPending ? (
            <LoaderCircle aria-hidden="true" className="animate-spin motion-reduce:animate-none" />
          ) : (
            <FileUp aria-hidden="true" />
          )}
          {t("students.import.preview")}
        </Button>
        <MutationError error={previewMutation.error} />
      </SectionCard>

      {preview && (
        <SectionCard
          title={t("students.import.step2")}
          description={t("students.import.previewNotice")}
        >
          <div className="flex flex-wrap gap-2" aria-live="polite">
            <Badge variant="outline">
              {t("students.import.summary.total", { count: preview.summary.total })}
            </Badge>
            <Badge variant="secondary">
              {t("students.import.summary.valid", { count: preview.summary.valid })}
            </Badge>
            <Badge variant={preview.summary.invalid > 0 ? "destructive" : "outline"}>
              {t("students.import.summary.invalid", { count: preview.summary.invalid })}
            </Badge>
          </div>
          <div className="max-h-[28rem] overflow-auto rounded-lg border">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>{t("students.import.columns.row")}</TableHead>
                  <TableHead>{t("students.fields.code")}</TableHead>
                  <TableHead>{t("students.fields.name")}</TableHead>
                  <TableHead>{t("students.fields.email")}</TableHead>
                  <TableHead>{t("students.import.columns.result")}</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {preview.rows.map((row) => (
                  <TableRow key={row.row} data-status={row.status}>
                    <TableCell>{row.row}</TableCell>
                    <TableCell className="font-mono text-xs">
                      {row.student_code ?? t("students.import.generated")}
                    </TableCell>
                    <TableCell>{row.name ?? "—"}</TableCell>
                    <TableCell className="break-all">{row.email ?? "—"}</TableCell>
                    <TableCell>
                      {row.status === "valid" ? (
                        <Badge variant="secondary">{t("students.import.valid")}</Badge>
                      ) : (
                        <ul className="space-y-1 text-sm text-destructive">
                          {row.errors.map((error, index) => (
                            <li key={`${error.field}-${index}`}>
                              {t("students.import.rowError", {
                                field: error.field,
                                message: error.message,
                              })}
                            </li>
                          ))}
                        </ul>
                      )}
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          <div className="flex flex-wrap gap-2">
            <Button type="button" variant="outline" onClick={downloadReport}>
              <Download aria-hidden="true" />
              {t("students.import.downloadReport")}
            </Button>
          </div>
          {preview.summary.invalid > 0 ? (
            <Alert variant="destructive">
              <AlertDescription>{t("students.import.fixRows")}</AlertDescription>
            </Alert>
          ) : (
            <div className="space-y-3">
              <p className="text-sm">
                {t("students.import.confirmText", { count: preview.summary.valid })}
              </p>
              <Button type="button" disabled={executeMutation.isPending} onClick={runImport}>
                {executeMutation.isPending ? (
                  <LoaderCircle
                    aria-hidden="true"
                    className="animate-spin motion-reduce:animate-none"
                  />
                ) : (
                  <Upload aria-hidden="true" />
                )}
                {t("students.import.confirm", { count: preview.summary.valid })}
              </Button>
            </div>
          )}
          {executeError && (
            <Alert variant="destructive">
              <AlertDescription>
                <p>{t(executeError.key, executeError.params)}</p>
                {executeRowErrors.length > 0 ? (
                  <ul
                    className="mt-2 list-disc space-y-1 ps-5"
                    aria-label={t("students.import.rowErrorsLabel")}
                  >
                    {executeRowErrors.map((error) => (
                      <li key={`${error.row}-${error.field}`}>
                        {t("students.import.rowNumberError", {
                          row: error.row,
                          field: error.field,
                          message: error.message,
                        })}
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p>{t("students.import.previewAgain")}</p>
                )}
              </AlertDescription>
            </Alert>
          )}
        </SectionCard>
      )}
    </PageContainer>
  );
}
