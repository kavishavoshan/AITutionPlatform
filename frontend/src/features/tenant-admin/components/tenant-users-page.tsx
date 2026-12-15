"use client";

import Link from "next/link";
import { useEffect, useState, type ReactNode } from "react";
import { Search } from "lucide-react";

import { DataPagination } from "@/components/common/pagination/data-pagination";
import { EmptyState, ErrorState, LoadingState } from "@/components/common/states";
import { NativeSelect } from "@/components/forms/native-select";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Badge } from "@/components/ui/badge";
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
import {
  useActiveTenant,
  useTenantPermission,
} from "@/features/auth/components/active-tenant-provider";
import { CreateUserDialog } from "@/features/tenant-admin/components/create-user-dialog";
import { ROLE_LABELS } from "@/features/tenant-admin/components/role-labels";
import { useTenantUsers } from "@/hooks/tenant-admin/use-tenant-users";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { tenantWorkspacePath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";
import type { TenantUser, UserListFilters } from "@/types/tenant-admin";

const SEARCH_DEBOUNCE_MS = 300;

export function StatusBadge({ user }: { user: TenantUser }) {
  const { t } = useLocale();
  const active = user.membership_status === "active" && user.account_status === "active";

  return (
    <Badge variant={active ? "secondary" : "outline"}>
      {active
        ? t("tenantUsers.status.active")
        : user.account_status !== "active"
          ? t("tenantUsers.status.accountDisabled")
          : t("tenantUsers.status.disabled")}
    </Badge>
  );
}

export function RoleBadges({ user }: { user: TenantUser }) {
  const { t } = useLocale();

  if (user.roles.length === 0) {
    return <span className="text-muted-foreground">—</span>;
  }

  return (
    <div className="flex flex-wrap gap-1">
      {user.roles.map((role) => (
        <Badge key={role} variant="outline">
          {t(ROLE_LABELS[role])}
        </Badge>
      ))}
    </div>
  );
}

export function TenantUsersPage() {
  const { t } = useLocale();
  const context = useActiveTenant();
  const canManage = useTenantPermission("tenant.users.manage");
  const [searchInput, setSearchInput] = useState("");
  const [filters, setFilters] = useState<UserListFilters>({
    search: "",
    role: "all",
    status: "all",
    page: 1,
  });

  // Debounce search input; changing filters returns to the first page.
  useEffect(() => {
    const timer = setTimeout(() => {
      setFilters((current) =>
        current.search === searchInput ? current : { ...current, search: searchInput, page: 1 },
      );
    }, SEARCH_DEBOUNCE_MS);

    return () => clearTimeout(timer);
  }, [searchInput]);

  const users = useTenantUsers(filters);

  if (!context) {
    return null;
  }

  const detailHref = (user: TenantUser) =>
    `${tenantWorkspacePath(context.tenant.slug, "owner", "tutors")}/${encodeURIComponent(user.membership_public_id)}`;

  let content: ReactNode;

  if (users.isPending) {
    content = <LoadingState message={t("tenantUsers.loading")} />;
  } else if (users.isError || !users.data) {
    const message = getLoadErrorMessage(users.error);
    content = (
      <ErrorState
        message={t(message.key, message.params)}
        requestId={message.requestId}
        onRetry={() => void users.refetch()}
      />
    );
  } else if (users.data.users.length === 0) {
    const filtered = filters.search !== "" || filters.role !== "all" || filters.status !== "all";
    content = (
      <EmptyState
        title={filtered ? t("tenantUsers.empty.filteredTitle") : t("tenantUsers.empty.title")}
        description={
          filtered ? t("tenantUsers.empty.filteredDescription") : t("tenantUsers.empty.description")
        }
      />
    );
  } else {
    content = (
      <div aria-busy={users.isFetching} className="space-y-2">
        {/* Cards on small screens */}
        <ul className="space-y-3 md:hidden" aria-label={t("tenantUsers.listLabel")}>
          {users.data.users.map((user) => (
            <li key={user.membership_public_id}>
              <Link
                href={detailHref(user)}
                className="block space-y-2 rounded-lg border p-3 outline-none hover:bg-muted/50 focus-visible:ring-3 focus-visible:ring-ring/50"
              >
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0">
                    <p className="truncate font-medium">{user.name}</p>
                    <p className="truncate text-sm text-muted-foreground">{user.email}</p>
                  </div>
                  <StatusBadge user={user} />
                </div>
                <RoleBadges user={user} />
              </Link>
            </li>
          ))}
        </ul>
        {/* Table on larger screens */}
        <div className="hidden md:block">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>{t("tenantUsers.fields.name")}</TableHead>
                <TableHead>{t("tenantUsers.fields.roles")}</TableHead>
                <TableHead>{t("tenantUsers.fields.status")}</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {users.data.users.map((user) => (
                <TableRow key={user.membership_public_id}>
                  <TableCell>
                    <Link
                      href={detailHref(user)}
                      className="font-medium underline-offset-4 outline-none hover:underline focus-visible:ring-3 focus-visible:ring-ring/50"
                    >
                      {user.name}
                    </Link>
                    <p className="text-sm text-muted-foreground">{user.email}</p>
                  </TableCell>
                  <TableCell>
                    <RoleBadges user={user} />
                  </TableCell>
                  <TableCell>
                    <StatusBadge user={user} />
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
        <DataPagination
          pagination={users.data.pagination}
          disabled={users.isFetching}
          onPageChange={(page) => setFilters((current) => ({ ...current, page }))}
        />
      </div>
    );
  }

  return (
    <PageContainer>
      <PageHeader
        title={t("tenantUsers.title")}
        description={t("tenantUsers.subtitle")}
        actions={canManage ? <CreateUserDialog /> : undefined}
      />
      <div role="search" className="grid gap-3 sm:grid-cols-[1fr_auto_auto]">
        <div className="relative">
          <Label htmlFor="tenant-user-search" className="sr-only">
            {t("tenantUsers.filters.search")}
          </Label>
          <Search
            aria-hidden="true"
            className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground"
          />
          <Input
            id="tenant-user-search"
            type="search"
            className="h-9 pl-8"
            maxLength={100}
            placeholder={t("tenantUsers.filters.search")}
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
          />
        </div>
        <div>
          <Label htmlFor="tenant-user-role" className="sr-only">
            {t("tenantUsers.filters.role")}
          </Label>
          <NativeSelect
            id="tenant-user-role"
            value={filters.role}
            onChange={(event) => {
              const role = event.target.value;
              if (
                role === "all" ||
                role === "tenant_owner" ||
                role === "tutor" ||
                role === "student"
              ) {
                setFilters((current) => ({ ...current, role, page: 1 }));
              }
            }}
          >
            <option value="all">{t("tenantUsers.filters.allRoles")}</option>
            <option value="tenant_owner">{t("tenantUsers.roles.tenant_owner")}</option>
            <option value="tutor">{t("tenantUsers.roles.tutor")}</option>
            <option value="student">{t("tenantUsers.roles.student")}</option>
          </NativeSelect>
        </div>
        <div>
          <Label htmlFor="tenant-user-status" className="sr-only">
            {t("tenantUsers.filters.status")}
          </Label>
          <NativeSelect
            id="tenant-user-status"
            value={filters.status}
            onChange={(event) => {
              const status = event.target.value;
              if (status === "all" || status === "active" || status === "disabled") {
                setFilters((current) => ({ ...current, status, page: 1 }));
              }
            }}
          >
            <option value="all">{t("tenantUsers.filters.allStatuses")}</option>
            <option value="active">{t("tenantUsers.status.active")}</option>
            <option value="disabled">{t("tenantUsers.status.disabled")}</option>
          </NativeSelect>
        </div>
      </div>
      {content}
    </PageContainer>
  );
}
