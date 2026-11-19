import { act } from "react";
import { createRoot, type Root } from "react-dom/client";
import { afterEach, expect, it } from "vitest";
import { page } from "vitest/browser";

import { LanguageLinks } from "../../src/_pages/technical/ui/language-links";

let root: Root;
afterEach(async () => {
  await act(() => root?.unmount());
  document.body.replaceChildren();
});

it("exposes named language links with the current locale and complete route", async () => {
  const container = document.createElement("div");
  document.body.append(container);
  root = createRoot(container);
  await act(() =>
    root.render(
      <LanguageLinks locale="ru" pathname="/ru/technical" query="tag=a&tag=b" label="Язык" />,
    ),
  );
  await expect.element(page.getByRole("navigation", { name: "Язык" })).toBeVisible();
  await expect
    .element(page.getByRole("link", { name: "English" }))
    .toHaveAttribute("href", "/en/technical?tag=a&tag=b");
  await expect
    .element(page.getByRole("link", { name: "Русский" }))
    .toHaveAttribute("aria-current", "page");
  await expect.element(page.getByRole("link", { name: "English" })).toHaveAttribute("lang", "en");
});
