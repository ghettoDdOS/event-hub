import type { ComponentProps } from "react";

import { cn } from "../lib/utils";

export function Alert({
  className,
  variant = "default",
  ...props
}: ComponentProps<"div"> & { variant?: "default" | "warning" }) {
  return (
    <div
      role="alert"
      data-slot="alert"
      className={cn(
        "flex items-start gap-2 rounded-md border p-3 text-sm [&>svg]:size-4 [&>svg]:shrink-0",
        variant === "warning" && "border-chart-3 bg-muted font-medium",
        className,
      )}
      {...props}
    />
  );
}
