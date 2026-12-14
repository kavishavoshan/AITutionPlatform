"use client";

import Link from "next/link";
import { ArrowRight } from "lucide-react";

import { EmptyState } from "@/components/common/states";
import { Badge } from "@/components/ui/badge";
import { Card, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import type { WorkspaceModule } from "@/lib/auth/workspaces";
import { useLocale } from "@/providers/locale-provider";

interface ModuleCardsProps<P extends string> {
  modules: WorkspaceModule<P>[];
  hrefFor: (module: WorkspaceModule<P>) => string;
}

/** Permission-filtered module overview. Shows no business data. */
export function ModuleCards<P extends string>({ modules, hrefFor }: ModuleCardsProps<P>) {
  const { t } = useLocale();

  if (modules.length === 0) {
    return (
      <EmptyState
        title={t("dashboard.noModules.title")}
        description={t("dashboard.noModules.description")}
      />
    );
  }

  return (
    <section aria-labelledby="workspace-modules-heading" className="space-y-3">
      <h2 id="workspace-modules-heading" className="text-lg font-semibold">
        {t("dashboard.modulesHeading")}
      </h2>
      <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        {modules.map((module) => {
          const Icon = module.icon;

          return (
            <li key={module.slug}>
              <Link
                href={hrefFor(module)}
                className="group block h-full rounded-xl outline-none focus-visible:ring-3 focus-visible:ring-ring/50"
              >
                <Card className="h-full transition-colors group-hover:bg-muted/50">
                  <CardHeader className="space-y-2">
                    <div className="flex items-center justify-between gap-2">
                      <span className="flex size-9 items-center justify-center rounded-lg bg-primary/10 text-primary">
                        <Icon aria-hidden="true" className="size-5" />
                      </span>
                      <Badge variant="secondary">{t("dashboard.upcoming")}</Badge>
                    </div>
                    <CardTitle className="flex items-center gap-1">
                      {t(module.labelKey)}
                      <ArrowRight
                        aria-hidden="true"
                        className="size-4 opacity-0 transition-opacity group-hover:opacity-100"
                      />
                    </CardTitle>
                    <CardDescription>{t(module.descriptionKey)}</CardDescription>
                  </CardHeader>
                </Card>
              </Link>
            </li>
          );
        })}
      </ul>
    </section>
  );
}

/** Clearly identified placeholder for modules delivered by later tasks. */
export function UpcomingModuleNotice({ title }: { title: string }) {
  const { t } = useLocale();

  return (
    <EmptyState
      title={t("module.upcoming.title", { module: title })}
      description={t("module.upcoming.description")}
    />
  );
}
