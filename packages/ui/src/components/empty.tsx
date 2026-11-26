import type { ComponentProps } from "react";

import { cn } from "../lib/utils";

function Empty({ className, ...props }: ComponentProps<"div">) {
  return (
    <div
      data-slot="empty"
      className={cn("grid min-w-0 place-items-center gap-3 px-4 py-10 text-center", className)}
      {...props}
    />
  );
}

function EmptyTitle({ className, ...props }: ComponentProps<"h2">) {
  return (
    <h2 data-slot="empty-title" className={cn("text-lg font-semibold", className)} {...props} />
  );
}

function EmptyDescription({ className, ...props }: ComponentProps<"p">) {
  return (
    <p
      data-slot="empty-description"
      className={cn("max-w-sm text-sm text-muted-foreground", className)}
      {...props}
    />
  );
}

export { Empty, EmptyDescription, EmptyTitle };
