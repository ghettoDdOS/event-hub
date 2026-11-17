import { expect, test } from "@playwright/test";

test("hydrates with monitoring disabled and makes no external requests", async ({
  page,
  baseURL,
}) => {
  const unexpected: string[] = [];
  const errors: string[] = [];
  const origin = new URL(baseURL!).origin;
  page.on("pageerror", (error) => errors.push(error.message));
  await page.route("**/*", async (route) => {
    const url = route.request().url();
    if (new URL(url).origin === origin) return route.continue();
    unexpected.push(url);
    return route.abort();
  });
  await page.goto("/en/technical");
  await page.getByRole("button", { name: "Check API" }).click();
  await expect(page.getByRole("textbox", { name: "Request ID" })).toBeFocused();
  await expect(page.locator('[aria-invalid="true"]')).toBeVisible();
  expect(await page.evaluate(() => "__SENTRY__" in globalThis)).toBe(false);
  expect(unexpected).toEqual([]);
  expect(errors).toEqual([]);
});
