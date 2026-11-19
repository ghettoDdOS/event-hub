import { expect, test } from "vitest";

import { cn } from "../../src/lib/utils";

test("consumer utilities override conflicts and preserve conditional and variant classes", () => {
  expect(
    cn(
      "px-2 text-sm hover:bg-primary",
      { hidden: false },
      ["px-4"],
      { "font-medium": true },
      "hover:bg-muted",
    ),
  ).toBe("text-sm px-4 font-medium hover:bg-muted");
});
