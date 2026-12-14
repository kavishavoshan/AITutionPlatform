"use client";

import Link from "next/link";
import { useEffect, useState, type ReactNode } from "react";
import { useParams } from "next/navigation";
import { ArrowLeft, Info, Search } from "lucide-react";

import { DataPagination } from "@/components/common/pagination/data-pagination";
import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { NativeSelect } from "@/components/forms/native-select";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { buttonVariants } from "@/components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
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
import { PageNotFoundState } from "@/features/auth/components/auth-states";
import { usePlatformTenant, usePlatformTenants } from "@/hooks/tenant-admin/use-platform-tenants";
import { ApiError } from "@/lib/api/api-error";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { publicIdSchema } from "@/lib/auth/schemas";
import { platformModulePath } from "@/lib/auth/workspaces";
import type { TranslationKey } from "@/lib/i18n/messages/en";
import { useLocale } from "@/providers/locale-provider";
import type { PlatformTenantFilters } from "@/services/platform/tenants-service";
import type { PlatformTenant } from "@/types/tenant-admin";

const STATUS_LABELS: Record<PlatformTenant["status"], TranslationKey> = {
  active: "tenantSettings.status.active",
  suspended: "tenantSettings.status.suspended",
  closed: "tenantSettings.status.closed",
};

function useDateFormatter() {
  const { locale } = useLocale();

  return (value: string | null) =>
    value
      ? new Intl.DateTimeFormat(locale === "si" ? "si-LK" : "en-GB", {
          dateStyle: "medium",
        }).format(new Date(value))
      : "—";
}

function TenantStatusBadge({ status }: { status: PlatformTenant["status"] }) {
  const { t } = useLocale();

  return (
    <Badge variant={status === "active" ? "secondary" : "outline"}>
      {t(STATUS_LABELS[status])}
    </Badge>
  );
}

const detailPath = (tenant: PlatformTenant) =>
  `${platformModulePath("tenants")}/${encodeURIComponent(tenant.public_id)}`;

export function PlatformTenantsPage() {
  const { t } = useLocale();
  const date = useDateFormatter();
  const [searchInput, setSearchInput] = useState("");
  const [filters, setFilters] = useState<PlatformTenantFilters>({
    search: "",
    status: "all",
    page: 1,
  });

  useEffect(() => {
    const timer = setTimeout(() => {
      setFilters((current) =>
        current.search === searchInput ? current : { ...current, search: searchInput, page: 1 },
      );
    }, 300);

    return () => clearTimeout(timer);
  }, [searchInput]);

  const tenants = usePlatformTenants(filters);

  let content: ReactNode;

  if (tenants.isPending) {
    content = <LoadingState />;
  } else if (tenants.isError || !tenants.data) {
    const message = getLoadErrorMessage(tenants.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void tenants.refetch()}
      />
    );
  } else if (tenants.data.tenants.length === 0) {
    content = (
      <EmptyState
        title={t("platformTenants.empty.title")}
        description={t("platformTenants.empty.description")}
      />
    );
  } else {
    content = (
      <div aria-busy={tenants.isFetching}>
        <div className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>{t("platformTenants.fields.name")}</TableHead>
                <TableHead>{t("platformTenants.fields.status")}</TableHead>
                <TableHead>{t("platformTenants.fields.members")}</TableHead>
                <TableHead>{t("platformTenants.fields.created")}</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {tenants.data.tenants.map((tenant) => (
                <TableRow key={tenant.public_id}>
                  <TableCell>
                    <Link
                      href={detailPath(tenant)}
                      className="font-medium underline-offset-4 hover:underline"
                    >
                      {tenant.name}
                    </Link>
                    <p className="font-mono text-xs text-muted-foreground">{tenant.slug}</p>
                  </TableCell>
                  <TableCell>
                    <TenantStatusBadge status={tenant.status} />
                  </TableCell>
                  <TableCell>{tenant.active_member_count}</TableCell>
                  <TableCell>{date(tenant.created_at)}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
        <DataPagination
          pagination={tenants.data.pagination}
          disabled={tenants.isFetching}
          onPageChange={(page) => setFilters((current) => ({ ...current, page }))}
        />
      </div>
    );
  }

  return (
    <PageContainer>
      <PageHeader title={t("platformTenants.title")} description={t("platformTenants.subtitle")} />
      <div role="search" className="grid gap-3 sm:grid-cols-[1fr_auto]">
        <div className="relative">
          <Label htmlFor="platform-tenant-search" className="sr-only">
            {t("platformTenants.filters.search")}
          </Label>
          <Search
            aria-hidden="true"
            className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
          />
          <Input
            id="platform-tenant-search"
            type="search"
            className="h-9 pl-8"
            maxLength={100}
            placeholder={t("platformTenants.filters.search")}
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
          />
        </div>
        <div>
          <Label htmlFor="platform-tenant-status" className="sr-only">
            {t("platformTenants.filters.status")}
          </Label>
          <NativeSelect
            id="platform-tenant-status"
            value={filters.status}
            onChange={(event) => {
              const status = event.target.value;
              if (
                status === "all" ||
                status === "active" ||
                status === "suspended" ||
                status === "closed"
              ) {
                setFilters((current) => ({ ...current, status, page: 1 }));
              }
            }}
          >
            <option value="all">{t("platformTenants.filters.allStatuses")}</option>
            <option value="active">{t("tenantSettings.status.active")}</option>
            <option value="suspended">{t("tenantSettings.status.suspended")}</option>
            <option value="closed">{t("tenantSettings.status.closed")}</option>
          </NativeSelect>
        </div>
      </div>
      {content}
    </PageContainer>
  );
}

export function PlatformTenantDetailPage() {
  const { t } = useLocale();
  const date = useDateFormatter();
  const params = useParams<{ tenantId: string }>();
  const tenantId = publicIdSchema.safeParse(params.tenantId).success ? params.tenantId : "";
  const tenant = usePlatformTenant(tenantId);

  const backLink = (
    <Link href={platformModulePath("tenants")} className={buttonVariants({ variant: "outline" })}>
      <ArrowLeft aria-hidden="true" />
      {t("platformTenants.back")}
    </Link>
  );

  if (tenantId === "" || (tenant.error instanceof ApiError && tenant.error.status === 404)) {
    return (
      <PageContainer>
        <PageNotFoundState />
        <div className="flex justify-center">{backLink}</div>
      </PageContainer>
    );
  }

  let content: ReactNode;

  if (tenant.isPending) {
    content = <LoadingState />;
  } else if (tenant.isError || !tenant.data) {
    const message = getLoadErrorMessage(tenant.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void tenant.refetch()}
      />
    );
  } else {
    const data = tenant.data;
    const items: { label: string; value: ReactNode }[] = [
      {
        label: t("platformTenants.fields.slug"),
        value: <span className="font-mono">{data.slug}</span>,
      },
      {
        label: t("platformTenants.fields.status"),
        value: <TenantStatusBadge status={data.status} />,
      },
      { label: t("platformTenants.fields.timezone"), value: data.timezone },
      { label: t("platformTenants.fields.activated"), value: date(data.activated_at) },
      { label: t("platformTenants.fields.created"), value: date(data.created_at) },
      { label: t("platformTenants.fields.members"), value: data.active_member_count },
      { label: t("tenantUsers.roles.tenant_owner"), value: data.active_role_counts.tenant_owner },
      { label: t("tenantUsers.roles.tutor"), value: data.active_role_counts.tutor },
      { label: t("tenantUsers.roles.student"), value: data.active_role_counts.student },
    ];

    content = (
      <div className="space-y-6">
        <Card>
          <CardHeader>
            <CardTitle>
              <h2 className="text-lg font-semibold">{t("platformTenants.detail.overview")}</h2>
            </CardTitle>
          </CardHeader>
          <CardContent>
            <dl className="grid gap-4 text-sm sm:grid-cols-3">
              {items.map((item) => (
                <div key={item.label}>
                  <dt className="text-muted-foreground">{item.label}</dt>
                  <dd>{item.value}</dd>
                </div>
              ))}
            </dl>
          </CardContent>
        </Card>
        <Alert>
          <Info aria-hidden="true" />
          <AlertDescription>{t("platformTenants.detail.lifecycleDeferred")}</AlertDescription>
        </Alert>
      </div>
    );
  }

  return (
    <PageContainer className="max-w-4xl">
      <PageHeader
        title={tenant.data?.name ?? t("platformTenants.detail.title")}
        description={t("platformTenants.detail.description")}
        actions={backLink}
      />
      {content}
    </PageContainer>
  );
}
