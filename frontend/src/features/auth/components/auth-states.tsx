"use client";

import Link from "next/link";
import type { ReactNode } from "react";
import { Building2, CircleAlert, ShieldX } from "lucide-react";

import { ErrorState, LoadingState } from "@/components/common/states";
import { buttonVariants } from "@/components/ui/button";
import { useLocale } from "@/providers/locale-provider";
import type { LocalizedMessage } from "@/lib/auth/error-messages";
import { WORKSPACES_PATH } from "@/lib/auth/redirects";

/** Centered full-height wrapper for page-level authentication states. */
export function FullPageState({ children }: { children: ReactNode }) {
  return (
    <main
      id="main-content"
      className="flex min-h-screen w-full items-center justify-center bg-background p-[var(--app-page-padding)]"
    >
      <div className="w-full max-w-md">{children}</div>
    </main>
  );
}

export function AuthLoadingState({ message }: { message?: string }) {
  const { t } = useLocale();

  return <LoadingState message={message ?? t("auth.state.checkingSession")} />;
}

export function AuthErrorState({
  message,
  onRetry,
}: {
  message: LocalizedMessage;
  onRetry?: () => void;
}) {
  const { t } = useLocale();

  return (
    <ErrorState
      title={t("auth.state.errorTitle")}
      message={t(message.key, message.params)}
      requestId={message.requestId}
      onRetry={onRetry}
    />
  );
}

interface NoticeStateProps {
  icon: ReactNode;
  title: string;
  description: string;
  action?: ReactNode;
}

function NoticeState({ icon, title, description, action }: NoticeStateProps) {
  return (
    <section
      role="alert"
      className="flex min-h-40 flex-col items-center justify-center gap-3 rounded-lg border p-6 text-center"
    >
      {icon}
      <h1 className="text-lg font-semibold">{title}</h1>
      <p className="text-sm text-muted-foreground">{description}</p>
      {action}
    </section>
  );
}

function WorkspacesLink() {
  const { t } = useLocale();

  return (
    <Link href={WORKSPACES_PATH} className={buttonVariants({ variant: "outline" })}>
      {t("auth.actions.chooseWorkspace")}
    </Link>
  );
}

export function AccessDeniedState({ action }: { action?: ReactNode }) {
  const { t } = useLocale();

  return (
    <NoticeState
      icon={<ShieldX aria-hidden="true" className="size-8 text-destructive" />}
      title={t("auth.accessDenied.title")}
      description={t("auth.accessDenied.description")}
      action={action ?? <WorkspacesLink />}
    />
  );
}

export function TenantUnavailableState() {
  const { t } = useLocale();

  return (
    <NoticeState
      icon={<Building2 aria-hidden="true" className="size-8 text-muted-foreground" />}
      title={t("auth.tenantUnavailable.title")}
      description={t("auth.tenantUnavailable.description")}
      action={<WorkspacesLink />}
    />
  );
}

export function PageNotFoundState() {
  const { t } = useLocale();

  return (
    <NoticeState
      icon={<CircleAlert aria-hidden="true" className="size-8 text-muted-foreground" />}
      title={t("auth.pageNotFound.title")}
      description={t("auth.pageNotFound.description")}
    />
  );
}
