import { expect, test } from "@playwright/test";

test("unprefixed nested route redirects to Russian regardless of browser preference or cookie", async ({
  page,
  context,
}) => {
  await context.setExtraHTTPHeaders({ "Accept-Language": "en-US,en;q=0.9" });
  await context.addCookies([{ name: "NEXT_LOCALE", value: "en", domain: "127.0.0.1", path: "/" }]);
  const response = await page.goto("/technical?tag=a&tag=b&q=%D1%82%D0%B5%D1%81%D1%82");
  expect(response?.status()).toBe(200);
  await expect(page).toHaveURL(/\/ru\/technical\?tag=a&tag=b&q=%D1%82%D0%B5%D1%81%D1%82$/);
  await expect(page.locator("html")).toHaveAttribute("lang", "ru");
  await expect(page.getByRole("heading", { level: 1 })).toHaveText("Техническая страница EventHub");
});

test("language navigation preserves nested path and query after both reloads", async ({ page }) => {
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await page.goto("/ru/technical?tag=a&tag=b&q=hello%20world");
  await page.getByRole("link", { name: "English" }).click();
  await expect(page).toHaveURL(/\/en\/technical\?tag=a&tag=b&q=hello(?:%20|\+)world$/);
  await expect(page.getByRole("heading", { level: 1 })).toHaveText("EventHub technical page");
  await page.reload();
  await expect(page.locator("html")).toHaveAttribute("lang", "en");
  await expect(page).toHaveTitle("Technical page | EventHub");
  await page.getByRole("link", { name: "Русский" }).click();
  await expect(page).toHaveURL(/\/ru\/technical\?tag=a&tag=b&q=hello(?:%20|\+)world$/);
  await page.reload();
  await expect(page.locator("html")).toHaveAttribute("lang", "ru");
  expect(errors).toEqual([]);
});

test("direct locale URLs render server HTML and root defaults to Russian", async ({ request }) => {
  for (const [locale, heading] of [
    ["ru", "Техническая страница EventHub"],
    ["en", "EventHub technical page"],
  ]) {
    const response = await request.get(`/${locale}/technical`);
    expect(response.status()).toBe(200);
    expect(await response.text()).toContain(`<html lang="${locale}">`);
    expect(await response.text()).toContain(heading);
  }
  const root = await request.get("/?from=root", { maxRedirects: 0 });
  expect(root.status()).toBe(307);
  expect(root.headers().location).toMatch(/\/ru\?from=root$/);
});

test("unsupported locales and technical assets return actual 404 without locale redirects", async ({
  request,
}) => {
  for (const path of [
    "/de",
    "/eng/technical",
    "/fr/technical",
    "/pt-BR/technical",
    "/api/missing",
    "/missing.svg",
    "/_next/missing.js",
  ]) {
    const response = await request.get(path, { maxRedirects: 0 });
    expect(response.status(), path).toBe(404);
    expect(response.headers().location, path).toBeUndefined();
  }
});

test("shell fits viewport and supports visible keyboard focus", async ({ page, isMobile }) => {
  await page.goto("/ru/technical");
  await expect(page.getByRole("navigation", { name: "Язык" })).toBeVisible();
  await expect(page.getByRole("heading", { level: 1 })).toHaveCSS("font-size", "30px");
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(
    true,
  );
  if (!isMobile) {
    await page.keyboard.press("Tab");
    await expect(page.getByRole("link", { name: "К содержимому" })).toBeFocused();
    await page.keyboard.press("Tab");
    await page.keyboard.press("Tab");
    const english = page.getByRole("link", { name: "English" });
    await expect(english).toBeFocused();
    expect(await english.evaluate((element) => getComputedStyle(element).outlineStyle)).toBe(
      "solid",
    );
    await page.keyboard.press("Enter");
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("EventHub technical page");
  }
});
