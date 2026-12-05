import type { ComponentProps } from "react";

import { cn } from "../lib/utils";

export function Table({ label, className, ...props }: ComponentProps<"table"> & { label: string }) {
  return (
    <div
      role="region"
      aria-label={label}
      tabIndex={0}
      className="max-w-full overflow-auto rounded-md border border-border focus-visible:outline-2 focus-visible:outline-ring"
    >
      <table
        aria-label={label}
        className={cn(
          "w-full border-separate border-spacing-0 text-left text-sm [&_tbody>tr:last-child>*]:border-b-0",
          className,
        )}
        {...props}
      />
    </div>
  );
}

export function TableHead({ className, ...props }: ComponentProps<"th">) {
  return (
    <th
      scope="col"
      className={cn(
        "sticky top-0 border-b border-border bg-muted px-2 py-3 font-semibold sm:px-4",
        className,
      )}
      {...props}
    />
  );
}

export function TableRowHead({ className, ...props }: ComponentProps<"th">) {
  return (
    <th
      scope="row"
      className={cn(
        "border-b border-border px-2 py-3 align-top font-medium wrap-anywhere sm:px-4",
        className,
      )}
      {...props}
    />
  );
}

export function TableCell({ className, ...props }: ComponentProps<"td">) {
  return (
    <td
      className={cn("border-b border-border px-2 py-3 align-top wrap-anywhere sm:px-4", className)}
      {...props}
    />
  );
}
