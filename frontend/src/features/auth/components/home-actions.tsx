"use client";

import Link from "next/link";
import { LogIn, ArrowRight } from "lucide-react";

import { buttonVariants } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { useSession } from "@/hooks/auth/use-session";
import { LOGIN_PATH } from "@/lib/auth/redirects";
import { resolveDefaultDestination } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";

export function HomeActions() {
  const { t } = useLocale();
  const session = useSession();

  if (session.status === "loading") {
    return <Skeleton className="h-9 w-full" aria-hidden="true" />;
  }

  if (session.status === "authenticated" && session.user) {
    return (
      <Link
        href={resolveDefaultDestination(session.user)}
        className={buttonVariants({ size: "lg", className: "w-full" })}
      >
        {t("home.continue")}
        <ArrowRight aria-hidden="true" />
      </Link>
    );
  }

  return (
    <Link href={LOGIN_PATH} className={buttonVariants({ size: "lg", className: "w-full" })}>
      <LogIn aria-hidden="true" />
      {t("auth.login.submit")}
    </Link>
  );
}
