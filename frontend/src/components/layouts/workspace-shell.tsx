"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useState, type ReactNode } from "react";
import type { LucideIcon } from "lucide-react";
import { GraduationCap, Menu } from "lucide-react";

import { LanguageSwitcher } from "@/components/common/language-switcher";
import { ThemeToggle } from "@/components/common/theme-toggle";
import { Button } from "@/components/ui/button";
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetTrigger } from "@/components/ui/sheet";
import { appConfig } from "@/config/app";
import { UserMenu } from "@/features/auth/components/user-menu";
import { cn } from "@/lib/utils";
import { useLocale } from "@/providers/locale-provider";

export interface WorkspaceNavItem {
  href: string;
  label: string;
  icon: LucideIcon;
  /** Match only the exact path (used for dashboard roots). */
  exact?: boolean;
}

export interface WorkspaceNavSection {
  id: string;
  label: string;
  items: WorkspaceNavItem[];
}

interface WorkspaceShellProps {
  contextName: string;
  contextLabel: string;
  sections: WorkspaceNavSection[];
  children: ReactNode;
}

function isActive(pathname: string, item: WorkspaceNavItem): boolean {
  return item.exact
    ? pathname === item.href
    : pathname === item.href || pathname.startsWith(`${item.href}/`);
}

function WorkspaceNav({
  sections,
  onNavigate,
}: {
  sections: WorkspaceNavSection[];
  onNavigate?: () => void;
}) {
  const pathname = usePathname();

  return (
    <div className="flex flex-col gap-6">
      {sections.map((section) => (
        <nav key={section.id} aria-label={section.label} className="space-y-1">
          <p className="px-2 text-xs font-medium tracking-wide text-muted-foreground uppercase">
            {section.label}
          </p>
          <ul className="space-y-0.5">
            {section.items.map((item) => {
              const active = isActive(pathname, item);
              const Icon = item.icon;

              return (
                <li key={item.href}>
                  <Link
                    href={item.href}
                    onClick={onNavigate}
                    aria-current={active ? "page" : undefined}
                    className={cn(
                      "flex items-center gap-2 rounded-md px-2 py-2 text-sm transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring/50",
                      active
                        ? "bg-primary/10 font-medium text-primary"
                        : "text-foreground/80 hover:bg-muted hover:text-foreground",
                    )}
                  >
                    <Icon aria-hidden="true" className="size-4 shrink-0" />
                    <span className="truncate">{item.label}</span>
                  </Link>
                </li>
              );
            })}
          </ul>
        </nav>
      ))}
    </div>
  );
}

function Brand() {
  return (
    <div className="flex items-center gap-2 font-semibold">
      <GraduationCap aria-hidden="true" className="size-6 text-primary" />
      <span className="truncate">{appConfig.name}</span>
    </div>
  );
}

/** Shared responsive layout for every authorized workspace. */
export function WorkspaceShell({
  contextName,
  contextLabel,
  sections,
  children,
}: WorkspaceShellProps) {
  const { t } = useLocale();
  const [mobileOpen, setMobileOpen] = useState(false);

  return (
    <div className="flex min-h-screen w-full">
      <a
        href="#main-content"
        className="sr-only z-50 rounded-md bg-background px-3 py-2 focus:not-sr-only focus:fixed focus:top-2 focus:left-2"
      >
        {t("common.skipToContent")}
      </a>

      <aside className="sticky top-0 hidden h-screen w-64 shrink-0 flex-col gap-6 overflow-y-auto border-r bg-sidebar p-4 text-sidebar-foreground lg:flex">
        <Brand />
        <WorkspaceNav sections={sections} />
      </aside>

      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-30 flex h-14 items-center gap-2 border-b bg-background/95 px-[var(--app-page-padding)] backdrop-blur">
          <Sheet open={mobileOpen} onOpenChange={setMobileOpen}>
            <SheetTrigger
              render={
                <Button
                  variant="ghost"
                  size="icon"
                  className="lg:hidden"
                  aria-label={t("navigation.openMenu")}
                />
              }
            >
              <Menu aria-hidden="true" />
            </SheetTrigger>
            <SheetContent side="left" className="overflow-y-auto p-4">
              <SheetHeader className="p-0">
                <SheetTitle>
                  <Brand />
                </SheetTitle>
              </SheetHeader>
              <WorkspaceNav sections={sections} onNavigate={() => setMobileOpen(false)} />
            </SheetContent>
          </Sheet>

          <div className="min-w-0 flex-1">
            <p className="truncate text-sm font-semibold">{contextName}</p>
            <p className="truncate text-xs text-muted-foreground">{contextLabel}</p>
          </div>

          <div className="hidden sm:block">
            <LanguageSwitcher />
          </div>
          <ThemeToggle />
          <UserMenu />
        </header>

        {children}

        <div className="border-t p-[var(--app-page-padding)] sm:hidden">
          <LanguageSwitcher />
        </div>
      </div>
    </div>
  );
}
