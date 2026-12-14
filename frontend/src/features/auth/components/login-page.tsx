"use client";

import { useEffect } from "react";
import { useSearchParams } from "next/navigation";
import { useQueryClient } from "@tanstack/react-query";
import { CircleAlert, GraduationCap, Info, Languages, ScanText, ShieldCheck } from "lucide-react";

import { LanguageSwitcher } from "@/components/common/language-switcher";
import { ThemeToggle } from "@/components/common/theme-toggle";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { appConfig } from "@/config/app";
import { AuthLoadingState } from "@/features/auth/components/auth-states";
import { LoginForm } from "@/features/auth/components/login-form";
import { useRedirect } from "@/hooks/auth/use-redirect";
import { useSession } from "@/hooks/auth/use-session";
import { getLoadErrorMessage } from "@/lib/auth/error-messages";
import {
  REASON_PARAM,
  RETURN_TO_PARAM,
  parseSessionEndReason,
  sanitizeReturnTo,
} from "@/lib/auth/redirects";
import { resolvePostLoginDestination } from "@/lib/auth/workspaces";
import { queryKeys } from "@/lib/query-keys";
import type { SessionState } from "@/types/auth";
import { useLocale } from "@/providers/locale-provider";

const HIGHLIGHTS = [
  { icon: ScanText, key: "auth.login.highlights.marking" },
  { icon: Languages, key: "auth.login.highlights.languages" },
  { icon: ShieldCheck, key: "auth.login.highlights.security" },
] as const;

export function LoginPage() {
  const { t } = useLocale();
  const searchParams = useSearchParams();
  const session = useSession();

  const returnTo = sanitizeReturnTo(searchParams.get(RETURN_TO_PARAM));
  const reason = parseSessionEndReason(searchParams.get(REASON_PARAM));

  // Signed-in users never see the form; they continue to their destination.
  const destination =
    session.status === "authenticated" && session.user
      ? resolvePostLoginDestination(session.user, returnTo)
      : null;

  useRedirect(destination);

  // The end reason has been carried to this page through the URL; clear it so
  // later guard redirects (e.g. Back to a protected page) keep a return URL and
  // do not show a stale notice.
  const client = useQueryClient();
  const staleReason = session.status === "unauthenticated" ? session.endReason : null;

  useEffect(() => {
    if (staleReason !== null) {
      client.setQueryData<SessionState>(queryKeys.auth.session(), {
        status: "unauthenticated",
        reason: null,
      });
    }
  }, [client, staleReason]);

  const sessionError = session.status === "error" ? getLoadErrorMessage(session.error) : null;

  return (
    <div className="grid min-h-screen w-full grid-cols-1 lg:grid-cols-2">
      <aside className="relative hidden flex-col justify-between overflow-hidden bg-primary p-10 text-primary-foreground lg:flex">
        <div className="flex items-center gap-2 text-lg font-semibold">
          <GraduationCap aria-hidden="true" className="size-7" />
          <span>{appConfig.name}</span>
        </div>

        <div className="max-w-md space-y-6">
          <p className="text-3xl leading-tight font-semibold">{t("auth.login.brandHeadline")}</p>
          <ul className="space-y-4">
            {HIGHLIGHTS.map(({ icon: Icon, key }) => (
              <li key={key} className="flex items-start gap-3">
                <Icon aria-hidden="true" className="mt-0.5 size-5 shrink-0" />
                <span className="text-primary-foreground/90">{t(key)}</span>
              </li>
            ))}
          </ul>
        </div>

        <p className="text-sm text-primary-foreground/80">{t("auth.login.brandFooter")}</p>
      </aside>

      <div className="flex flex-col">
        <header className="flex items-center justify-between gap-2 p-[var(--app-page-padding)]">
          <div className="flex min-w-0 items-center gap-2 font-semibold lg:invisible">
            <GraduationCap aria-hidden="true" className="size-6 shrink-0 text-primary" />
            <span className="truncate">{appConfig.name}</span>
          </div>
          <div className="flex shrink-0 items-center gap-1 [&_[role=group]]:flex-nowrap">
            <LanguageSwitcher />
            <ThemeToggle />
          </div>
        </header>

        <main
          id="main-content"
          className="flex flex-1 items-center justify-center p-[var(--app-page-padding)] pt-0"
        >
          <Card className="w-full max-w-md">
            <CardHeader className="space-y-1">
              <CardTitle>
                <h1 className="text-2xl font-semibold tracking-tight">{t("auth.login.title")}</h1>
              </CardTitle>
              <CardDescription>{t("auth.login.subtitle")}</CardDescription>
            </CardHeader>

            <CardContent className="space-y-5">
              {session.status === "loading" || session.status === "authenticated" ? (
                <AuthLoadingState
                  message={
                    session.status === "authenticated" ? t("auth.state.redirecting") : undefined
                  }
                />
              ) : (
                <>
                  {reason === "expired" && (
                    <Alert>
                      <Info aria-hidden="true" />
                      <AlertDescription>{t("auth.login.notices.expired")}</AlertDescription>
                    </Alert>
                  )}
                  {reason === "signed_out" && (
                    <Alert>
                      <Info aria-hidden="true" />
                      <AlertDescription>{t("auth.login.notices.signedOut")}</AlertDescription>
                    </Alert>
                  )}
                  {sessionError && (
                    <Alert variant="destructive">
                      <CircleAlert aria-hidden="true" />
                      <AlertDescription>
                        {t(sessionError.key, sessionError.params)}
                      </AlertDescription>
                    </Alert>
                  )}
                  <LoginForm />
                  <p className="text-center text-sm text-muted-foreground">
                    {t("auth.login.accountHelp")}
                  </p>
                </>
              )}
            </CardContent>
          </Card>
        </main>
      </div>
    </div>
  );
}
