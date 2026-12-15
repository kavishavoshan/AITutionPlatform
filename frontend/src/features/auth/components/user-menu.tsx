"use client";

import { useRouter } from "next/navigation";
import { ArrowLeftRight, KeyRound, LoaderCircle, LogOut } from "lucide-react";
import { toast } from "sonner";

import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { useLogout } from "@/hooks/auth/use-logout";
import { useSession } from "@/hooks/auth/use-session";
import { getLogoutErrorMessage } from "@/lib/auth/error-messages";
import { CHANGE_PASSWORD_PATH, WORKSPACES_PATH } from "@/lib/auth/redirects";
import { getWorkspaceEntryCount } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";

export function getInitials(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean);
  const first = parts[0]?.[0] ?? "";
  const last = parts.length > 1 ? (parts[parts.length - 1]?.[0] ?? "") : "";

  return `${first}${last}`.toUpperCase() || "?";
}

/** Signs out through the backend and reports failures honestly. */
export function useSignOut() {
  const { t } = useLocale();
  const logout = useLogout();

  const signOut = () => {
    if (logout.isPending) {
      return;
    }

    logout.mutate(undefined, {
      onError: (error) => {
        const message = getLogoutErrorMessage(error);

        toast.error(t("auth.logout.errors.title"), {
          description: t(message.key, message.params),
        });
      },
    });
  };

  return { signOut, isPending: logout.isPending };
}

export function SignOutButton() {
  const { t } = useLocale();
  const { signOut, isPending } = useSignOut();

  return (
    <Button type="button" variant="outline" onClick={signOut} disabled={isPending}>
      {isPending ? (
        <LoaderCircle aria-hidden="true" className="animate-spin motion-reduce:animate-none" />
      ) : (
        <LogOut aria-hidden="true" />
      )}
      {isPending ? t("auth.logout.pending") : t("navigation.logout")}
    </Button>
  );
}

export function UserMenu() {
  const { t } = useLocale();
  const router = useRouter();
  const { user } = useSession();
  const { signOut, isPending } = useSignOut();

  if (!user) {
    return null;
  }

  const canSwitch = getWorkspaceEntryCount(user) > 1;

  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        render={
          <Button
            variant="ghost"
            className="h-9 gap-2 px-1.5"
            aria-label={t("auth.userMenu.label", { name: user.name })}
          />
        }
      >
        <span
          aria-hidden="true"
          className="flex size-7 items-center justify-center rounded-full bg-primary text-xs font-semibold text-primary-foreground"
        >
          {getInitials(user.name)}
        </span>
        <span className="hidden max-w-40 truncate text-sm md:inline">{user.name}</span>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-64">
        <DropdownMenuGroup>
          <DropdownMenuLabel className="space-y-0.5">
            <span className="block truncate text-sm text-foreground">{user.name}</span>
            <span className="block truncate font-normal">{user.email}</span>
          </DropdownMenuLabel>
        </DropdownMenuGroup>
        <DropdownMenuSeparator />
        {canSwitch && (
          <DropdownMenuItem onClick={() => router.push(WORKSPACES_PATH)}>
            <ArrowLeftRight aria-hidden="true" />
            {t("auth.actions.switchWorkspace")}
          </DropdownMenuItem>
        )}
        <DropdownMenuItem onClick={() => router.push(CHANGE_PASSWORD_PATH)}>
          <KeyRound aria-hidden="true" />
          {t("password.menuItem")}
        </DropdownMenuItem>
        <DropdownMenuItem variant="destructive" disabled={isPending} onClick={signOut}>
          <LogOut aria-hidden="true" />
          {isPending ? t("auth.logout.pending") : t("navigation.logout")}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
