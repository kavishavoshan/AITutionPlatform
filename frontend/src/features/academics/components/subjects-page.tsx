"use client";

import { useState, type ReactNode } from "react";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { LoaderCircle, Pencil, Plus, Search } from "lucide-react";
import { toast } from "sonner";

import { DataPagination } from "@/components/common/pagination/data-pagination";
import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { ConfirmDialog } from "@/components/forms/confirm-dialog";
import { FormField } from "@/components/forms/form-field";
import { NativeSelect } from "@/components/forms/native-select";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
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
import { Textarea } from "@/components/ui/textarea";
import { RecordStatusBadge } from "@/features/academics/components/academic-badges";
import { MutationError } from "@/features/tenant-admin/components/mutation-feedback";
import { useFieldError } from "@/features/tenant-admin/components/use-field-error";
import { useSaveSubject, useSetSubjectActive, useSubjects } from "@/hooks/academics/use-academics";
import { useDebouncedSearch } from "@/hooks/academics/use-debounced-search";
import { subjectFormSchema } from "@/lib/academics/schemas";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { useLocale } from "@/providers/locale-provider";
import type {
  Subject,
  SubjectFormValues,
  SubjectInput,
  SubjectListFilters,
} from "@/types/academics";

function SubjectFormDialog({
  subject,
  open,
  onOpenChange,
}: {
  subject: Subject | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const { t } = useLocale();
  const fieldError = useFieldError();
  const mutation = useSaveSubject(subject?.public_id ?? null);
  const form = useForm<SubjectFormValues, unknown, SubjectInput>({
    resolver: zodResolver(subjectFormSchema),
    values: {
      code: subject?.code ?? "",
      name: subject?.name ?? "",
      description: subject?.description ?? "",
    },
  });
  const errors = form.formState.errors;

  const close = () => {
    mutation.reset();
    form.reset();
    onOpenChange(false);
  };

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!next && !mutation.isPending) close();
      }}
    >
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>
            {subject ? t("subjects.form.editTitle") : t("subjects.form.createTitle")}
          </DialogTitle>
          <DialogDescription>{t("subjects.form.description")}</DialogDescription>
        </DialogHeader>
        <form
          noValidate
          className="space-y-4"
          onSubmit={form.handleSubmit((input) =>
            mutation.mutate(input, {
              onSuccess: () => {
                toast.success(subject ? t("subjects.saved") : t("subjects.created"));
                close();
              },
            }),
          )}
        >
          <fieldset disabled={mutation.isPending} className="space-y-4">
            <FormField label={t("subjects.fields.code")} error={fieldError(errors.code?.message)}>
              {(control) => <Input {...control} autoComplete="off" {...form.register("code")} />}
            </FormField>
            <FormField label={t("subjects.fields.name")} error={fieldError(errors.name?.message)}>
              {(control) => <Input {...control} autoComplete="off" {...form.register("name")} />}
            </FormField>
            <FormField
              label={t("subjects.fields.description")}
              error={fieldError(errors.description?.message)}
            >
              {(control) => <Textarea {...control} rows={3} {...form.register("description")} />}
            </FormField>
          </fieldset>
          <MutationError error={mutation.error} />
          <DialogFooter>
            <Button type="button" variant="outline" disabled={mutation.isPending} onClick={close}>
              {t("common.cancel")}
            </Button>
            <Button type="submit" disabled={mutation.isPending}>
              {mutation.isPending && (
                <LoaderCircle
                  aria-hidden="true"
                  className="animate-spin motion-reduce:animate-none"
                />
              )}
              {t("common.save")}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

export function SubjectsPage() {
  const { t } = useLocale();
  const [filters, setFilters] = useState<SubjectListFilters>({
    search: "",
    status: "all",
    page: 1,
  });
  const [searchInput, setSearchInput] = useDebouncedSearch(setFilters);
  const subjects = useSubjects(filters);
  const statusMutation = useSetSubjectActive();
  const [editing, setEditing] = useState<{ subject: Subject | null } | null>(null);
  // The action is fixed when the dialog opens, so its wording cannot flip
  // while it closes.
  const [toggling, setToggling] = useState<{ subject: Subject; deactivate: boolean } | null>(null);
  const [lastToggle, setLastToggle] = useState<{ subject: Subject; deactivate: boolean } | null>(
    null,
  );

  let content: ReactNode;

  if (subjects.isPending) {
    content = <LoadingState message={t("subjects.loading")} />;
  } else if (subjects.isError || !subjects.data) {
    const message = getLoadErrorMessage(subjects.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void subjects.refetch()}
      />
    );
  } else if (subjects.data.subjects.length === 0) {
    content = (
      <EmptyState title={t("subjects.empty.title")} description={t("subjects.empty.description")} />
    );
  } else {
    content = (
      <div aria-busy={subjects.isFetching} className="space-y-2">
        <div className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>{t("subjects.fields.code")}</TableHead>
                <TableHead>{t("subjects.fields.name")}</TableHead>
                <TableHead className="hidden sm:table-cell">
                  {t("subjects.fields.classes")}
                </TableHead>
                <TableHead>{t("subjects.fields.status")}</TableHead>
                <TableHead>
                  <span className="sr-only">{t("subjects.actions")}</span>
                </TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {subjects.data.subjects.map((subject) => (
                <TableRow key={subject.public_id}>
                  <TableCell className="font-mono text-sm">{subject.code}</TableCell>
                  <TableCell>
                    <p className="font-medium">{subject.name}</p>
                    {subject.description && (
                      <p className="line-clamp-1 text-sm text-muted-foreground">
                        {subject.description}
                      </p>
                    )}
                  </TableCell>
                  <TableCell className="hidden sm:table-cell">{subject.class_count}</TableCell>
                  <TableCell>
                    <RecordStatusBadge status={subject.status} />
                  </TableCell>
                  <TableCell className="text-end">
                    <div className="flex justify-end gap-1">
                      <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => setEditing({ subject })}
                        aria-label={t("subjects.editNamed", { name: subject.name })}
                      >
                        <Pencil aria-hidden="true" />
                      </Button>
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => {
                          const action = { subject, deactivate: subject.status === "active" };
                          setToggling(action);
                          setLastToggle(action);
                        }}
                      >
                        {subject.status === "active"
                          ? t("academics.deactivate")
                          : t("academics.activate")}
                      </Button>
                    </div>
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
        <DataPagination
          pagination={subjects.data.pagination}
          disabled={subjects.isFetching}
          onPageChange={(page) => setFilters((current) => ({ ...current, page }))}
        />
      </div>
    );
  }

  const deactivating = lastToggle?.deactivate ?? false;
  const toggleName = lastToggle?.subject.name ?? "";

  return (
    <PageContainer>
      <PageHeader
        title={t("subjects.title")}
        description={t("subjects.subtitle")}
        actions={
          <Button type="button" onClick={() => setEditing({ subject: null })}>
            <Plus aria-hidden="true" />
            {t("subjects.create")}
          </Button>
        }
      />
      <div role="search" className="grid gap-3 sm:grid-cols-[1fr_auto]">
        <div className="relative">
          <Label htmlFor="subject-search" className="sr-only">
            {t("subjects.search")}
          </Label>
          <Search
            aria-hidden="true"
            className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
          />
          <Input
            id="subject-search"
            type="search"
            className="h-9 pl-8"
            maxLength={100}
            placeholder={t("subjects.search")}
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
          />
        </div>
        <div>
          <Label htmlFor="subject-status" className="sr-only">
            {t("subjects.fields.status")}
          </Label>
          <NativeSelect
            id="subject-status"
            value={filters.status}
            onChange={(event) => {
              const status = event.target.value;
              if (status === "all" || status === "active" || status === "inactive") {
                setFilters((current) => ({ ...current, status, page: 1 }));
              }
            }}
          >
            <option value="all">{t("academics.filters.allStatuses")}</option>
            <option value="active">{t("academics.status.active")}</option>
            <option value="inactive">{t("academics.status.inactive")}</option>
          </NativeSelect>
        </div>
      </div>
      {content}

      {editing && (
        <SubjectFormDialog
          subject={editing.subject}
          open
          onOpenChange={(open) => {
            if (!open) setEditing(null);
          }}
        />
      )}

      <ConfirmDialog
        open={toggling !== null}
        onOpenChange={(open) => {
          if (!open) setToggling(null);
        }}
        pending={statusMutation.isPending}
        destructive={deactivating}
        title={
          deactivating ? t("subjects.confirmDeactivateTitle") : t("subjects.confirmActivateTitle")
        }
        description={
          deactivating
            ? t("subjects.confirmDeactivateDescription", { name: toggleName })
            : t("subjects.confirmActivateDescription", { name: toggleName })
        }
        confirmLabel={deactivating ? t("academics.deactivate") : t("academics.activate")}
        onConfirm={() => {
          if (!toggling) return;
          statusMutation.mutate(
            { subjectPublicId: toggling.subject.public_id, active: !toggling.deactivate },
            {
              onSuccess: () => {
                setToggling(null);
                toast.success(t("subjects.saved"));
              },
              onError: (error) => {
                setToggling(null);
                const message = getLoadErrorMessage(error);
                toast.error(t(message.key, message.params));
              },
            },
          );
        }}
      />
    </PageContainer>
  );
}
