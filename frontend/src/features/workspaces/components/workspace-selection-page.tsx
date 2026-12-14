"use client";

import Link from "next/link";
import { Building2, ChevronRight, GraduationCap, ShieldCheck, UserX } from "lucide-react";

import { LanguageSwitcher } from "@/components/common/language-switcher";
import { ThemeToggle } from "@/components/common/theme-toggle";
import { PageContainer } from "@/components/layouts/page-container";
import { PageHeader } from "@/components/layouts/page-header";
import { Card, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { appConfig } from "@/config/app";
import { AuthErrorState, AuthLoadingState } from "@/features/auth/components/auth-states";
import { SignOutButton, UserMenu } from "@/features/auth/components/user-menu";
import { useAvailableTenants } from "@/hooks/auth/use-available-tenants";
import { useRedirect } from "@/hooks/auth/use-redirect";
import { useSession } from "@/hooks/auth/use-session";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import { PLATFORM_ADMIN_PATH } from "@/lib/auth/redirects";
import { canAccessPlatformWorkspace, tenantPath } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";

interface WorkspaceOption {
  key: string;
  href: string;
  title: string;
  description: string;
  icon: typeof Building2;
}

function WorkspaceCard({ option }: { option: WorkspaceOption }) {
  const Icon = option.icon;

  return (
    <Link
      href={option.href}
      className="group block rounded-xl outline-none focus-visible:ring-3 focus-visible:ring-ring/50"
    >
      <Card className="transition-colors group-hover:bg-muted/50">
        <CardHeader className="flex flex-row items-center gap-3">
          <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
            <Icon aria-hidden="true" className="size-5" />
          </span>
          <div className="min-w-0 flex-1 space-y-1">
            <CardTitle className="truncate">{option.title}</CardTitle>
            <CardDescription className="truncate">{option.description}</CardDescription>
          </div>
          <ChevronRight aria-hidden="true" className="size-4 text-muted-foreground" />
        </CardHeader>
      </Card>
    </Link>
  );
}

export function WorkspaceSelectionPage() {
  const { t } = useLocale();
  const { user } = useSession();
  const tenants = useAvailableTenants();

  const isPlatformAdmin = canAccessPlatformWorkspace(user);

  const options: WorkspaceOption[] = tenants.data
    ? [
        ...(isPlatformAdmin
          ? [
              {
                key: "platform",
                href: PLATFORM_ADMIN_PATH,
                title: t("workspace.platformName"),
                description: t("workspace.platformDescription"),
                icon: ShieldCheck,
              },
            ]
          : []),
        ...tenants.data.map((tenant) => ({
          key: tenant.public_id,
          href: tenantPath(tenant.slug),
          title: tenant.name,
          description: t("workspace.tenantDescription"),
          icon: Building2,
        })),
      ]
    : [];

  // Exactly one accessible workspace: select it automatically.
  const onlyOption = options.length === 1 ? (options[0]?.href ?? null) : null;

  useRedirect(onlyOption);

  let content;

  if (tenants.isError) {
    content = (
      <AuthErrorState
        message={getLoadErrorMessage(tenants.error)}
        onRetry={() => void tenants.refetch()}
      />
    );
  } else if (!tenants.data || onlyOption) {
    content = (
      <AuthLoadingState
        message={onlyOption ? t("auth.state.openingWorkspace") : t("auth.state.loadingWorkspaces")}
      />
    );
  } else if (options.length === 0) {
    content = (
      <section
        role="alert"
        className="flex flex-col items-center gap-3 rounded-lg border p-6 text-center"
      >
        <UserX aria-hidden="true" className="size-8 text-muted-foreground" />
        <h2 className="text-lg font-semibold">{t("workspace.none.title")}</h2>
        <p className="text-sm text-muted-foreground">{t("workspace.none.description")}</p>
        <SignOutButton />
      </section>
    );
  } else {
    content = (
      <ul className="grid gap-3" aria-label={t("workspace.listLabel")}>
        {options.map((option) => (
          <li key={option.key}>
            <WorkspaceCard option={option} />
          </li>
        ))}
      </ul>
    );
  }

  return (
    <div className="flex min-h-screen flex-col">
      <header className="flex h-14 items-center gap-2 border-b px-[var(--app-page-padding)]">
        <div className="flex min-w-0 flex-1 items-center gap-2 font-semibold">
          <GraduationCap aria-hidden="true" className="size-6 text-primary" />
          <span className="truncate">{appConfig.name}</span>
        </div>
        <div className="hidden sm:block">
          <LanguageSwitcher />
        </div>
        <ThemeToggle />
        <UserMenu />
      </header>
      <PageContainer className="max-w-2xl">
        <PageHeader
          title={t("workspace.select.title")}
          description={t("workspace.select.description")}
        />
        {content}
        <div className="sm:hidden">
          <LanguageSwitcher />
        </div>
      </PageContainer>
    </div>
  );
}
