import { expect, test } from "@playwright/test";

test("production form uses the public API, validates, preserves input and retries", async ({
  page,
}) => {
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));
  page.on("console", (message) => {
    if (message.type() === "error" && !message.text().startsWith("Failed to load resource:")) {
      errors.push(message.text());
    }
  });
  const calls: { url: string; id?: string }[] = [];
  let release: (() => void) | undefined;
  const pending = new Promise<void>((resolve) => {
    release = resolve;
  });
  await page.route("**/health/ready", async (route) => {
    const request = route.request();
    const headers = {
      "X-Request-ID": "fixture",
      "Access-Control-Expose-Headers": "X-Request-ID",
    };
    calls.push({ url: request.url(), id: request.headers()["x-request-id"] });
    if (calls.length === 1) {
      await pending;
      await route.fulfill({
        status: 422,
        contentType: "application/problem+json",
        headers,
        body: JSON.stringify({
          type: "about:blank",
          title: "private diagnostic",
          status: 422,
          code: "INVALID",
          requestId: "fixture",
          errors: { requestId: ["private field error"] },
        }),
      });
    } else {
      await route.fulfill({
        status: 200,
        contentType: "application/json",
        headers,
        body: JSON.stringify({ status: "ready" }),
      });
    }
  });
  await page.goto("/ru/technical");
  const input = page.getByRole("textbox", { name: "ID запроса" });
  const submit = page.getByRole("button", { name: "Проверить API" });
  await expect(input).toHaveAttribute("aria-invalid", "false");
  await submit.click();
  await expect(input).toBeFocused();
  await expect(input).toHaveAttribute("aria-invalid", "true");
  expect(calls).toHaveLength(0);
  await input.fill("  production-42  ");
  await page.keyboard.press("Tab");
  await expect(submit).toBeFocused();
  expect(await submit.evaluate((element) => element.matches(":focus-visible"))).toBe(true);
  await expect(submit).toHaveCSS("box-shadow", /3px/);
  await page.keyboard.press("Enter");
  await expect(page.getByRole("button", { name: "Проверка..." })).toBeDisabled();
  await expect(input).toHaveAttribute("readonly");
  release!();
  await expect(
    page.getByText("API отклонил запрос. Проверьте значение и повторите попытку."),
  ).toBeVisible();
  await expect(input).toHaveValue("  production-42  ");
  await expect(input).toBeFocused();
  expect(await page.locator("body").innerText()).not.toContain("private");
  await submit.click();
  await expect(page.getByRole("status")).toHaveText("API готов к работе.");
  await expect(input).toHaveAttribute("aria-invalid", "false");
  expect(calls).toHaveLength(2);
  for (const call of calls) {
    expect(new URL(call.url).origin).toBe(
      process.env.NEXT_PUBLIC_API_URL ?? "https://api.eventhub.example.test",
    );
    expect(call.id).toBe("production-42");
  }
  await expect(input).toHaveCSS("font-size", "16px");
  expect((await input.boundingBox())!.height).toBeGreaterThanOrEqual(48);
  expect((await submit.boundingBox())!.height).toBeGreaterThanOrEqual(48);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(
    true,
  );
  expect(errors).toEqual([]);
});
