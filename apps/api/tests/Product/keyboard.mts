import assert from "node:assert/strict";

import type { Locator, Page } from "playwright";

export async function tabTo(page: Page, target: Locator) {
  await target.waitFor({ state: "visible" });
  for (let attempt = 0; attempt < 40; attempt++) {
    if (await target.evaluate((element) => element === document.activeElement)) {
      assert.ok(
        await target.evaluate((element) => {
          const style = getComputedStyle(element);
          return (
            element.matches(":focus-visible") &&
            ((style.outlineStyle !== "none" && Number.parseFloat(style.outlineWidth) > 0) ||
              style.boxShadow !== "none")
          );
        }),
        "keyboard focus has a visible outline or ring",
      );
      return;
    }
    await page.keyboard.press("Tab");
  }
  throw new Error("The control cannot be reached with Tab");
}

export async function activate(page: Page, target: Locator) {
  await tabTo(page, target);
  await page.keyboard.press("Enter");
}

export async function enter(page: Page, target: Locator, text: string) {
  await tabTo(page, target);
  await page.keyboard.press("ControlOrMeta+A");
  await page.keyboard.insertText(text);
}
