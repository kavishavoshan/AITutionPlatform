import type { ReactNode } from "react";

import { cn } from "@/lib/utils";

interface PageContainerProps {
  children: ReactNode;
  className?: string;
}

export function PageContainer({ children, className }: PageContainerProps) {
  return (
    <main
      id="main-content"
      className={cn(
        "mx-auto w-full max-w-[var(--app-content-width)]",
        "space-y-[var(--app-section-gap)]",
        "p-[var(--app-page-padding)]",
        className,
      )}
    >
      {children}
    </main>
  );
}
