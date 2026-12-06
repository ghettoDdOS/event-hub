"use client";

import { buttonVariants, type ButtonLink } from "@eventhub/ui/button";
import Link from "next/link";
import type { ComponentProps } from "react";

type Props = ComponentProps<typeof Link> &
  Pick<ComponentProps<typeof ButtonLink>, "variant" | "size">;

export function WorkspaceLink({ className, variant, size, ...props }: Props) {
  return (
    <Link
      {...props}
      prefetch={false}
      data-slot="button"
      className={buttonVariants({ variant, size, className })}
    />
  );
}
