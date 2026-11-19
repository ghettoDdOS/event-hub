import { createElement, type ComponentProps } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it } from "vitest";

import { Button } from "../../src/components/button";

describe("Button server rendering", () => {
  it.each([false, true])(
    "merges consumer callback classes with variant and size when disabled=%s",
    (disabled) => {
      const html = renderToStaticMarkup(
        createElement(
          Button,
          {
            disabled,
            variant: "secondary",
            size: "sm",
            className: (state) =>
              state.disabled ? "consumer-disabled h-12" : "consumer-enabled h-10",
          },
          "Continue",
        ),
      );

      expect(html).toContain(disabled ? "consumer-disabled" : "consumer-enabled");
      expect(html).toContain(disabled ? "h-12" : "h-10");
      expect(html).not.toContain("h-7");
      expect(html).toContain("bg-secondary");
      expect(html).toContain("px-2.5");
      expect(html).toContain("inline-flex");
    },
  );

  it("keeps string consumer classes and lets them override size utilities", () => {
    const html = renderToStaticMarkup(
      createElement(Button, { className: "consumer-string h-12" }, "Continue"),
    );

    expect(html).toContain("consumer-string");
    expect(html).toContain("h-12");
    expect(html).not.toContain("h-8");
    expect(html).toContain("bg-primary");
  });

  it.each<{ className: ComponentProps<typeof Button>["className"] }>([
    { className: undefined },
    { className: () => undefined },
  ])("keeps default styles when className returns no classes ($className)", ({ className }) => {
    const html = renderToStaticMarkup(createElement(Button, { className }, "Continue"));

    expect(html).toContain("inline-flex");
    expect(html).toContain("bg-primary");
    expect(html).toContain("h-8");
    expect(html).not.toContain("undefined");
  });
});
