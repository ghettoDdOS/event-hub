import { expect, test } from "@playwright/test";

const id = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";

test("retains a permitted destination across locales without embedding session secrets", async ({
  page,
  context,
  baseURL,
}) => {
  await context.addCookies([{ name: "eventhub_session", value: "booking-account", url: baseURL! }]);
  const response = await page.goto(
    `/ru/sign-in?${new URLSearchParams({ next: `/ru/orders/${id}` })}`,
  );
  expect(response?.headers()["cache-control"]).toContain("no-store");
  const html = await response!.text();
  expect(html).not.toContain("private-profile@example.test");
  expect(html).not.toContain("private-fixture-session-token");
  await expect(page.getByRole("heading", { name: "Ваш аккаунт" })).toBeVisible();
  await expect(page.getByRole("link", { name: "Продолжить" })).toHaveAttribute(
    "href",
    `/ru/orders/${id}`,
  );
  await page.getByRole("link", { name: "English" }).click();
  await expect(page.getByRole("link", { name: "Continue" })).toHaveAttribute(
    "href",
    `/en/orders/${id}`,
  );
  await context.addCookies([
    { name: "eventhub_session", value: "expired-booking-account", url: baseURL! },
  ]);
  await page.reload();
  await expect(page.getByRole("heading", { name: "Sign in" })).toBeVisible();
  await expect(page.getByText("Booking Fixture")).toHaveCount(0);
  expect(new URL(page.url()).searchParams.get("next")).toBe(`/en/orders/${id}`);
});

test("leaves the account after a successful logout and no longer shows the private view", async ({
  page,
  context,
  baseURL,
}) => {
  const origin = new URL(baseURL!).origin;
  const headers = {
    "Access-Control-Allow-Origin": origin,
    "Access-Control-Allow-Credentials": "true",
    "Access-Control-Expose-Headers": "X-Request-ID",
    "Cache-Control": "no-store",
    "X-Request-ID": "fixture-logout",
  };
  await context.addCookies([{ name: "eventhub_session", value: "booking-account", url: origin }]);
  await page.route("**/api/csrf", async (route) => {
    await route.fulfill({ headers, json: { token: "logout-fixture-token" } });
  });
  await page.route("**/api/identity/session", async (route) => {
    const request = route.request();
    if (request.method() === "OPTIONS") {
      await route.fulfill({
        status: 204,
        headers: {
          ...headers,
          "Access-Control-Allow-Methods": "DELETE",
          "Access-Control-Allow-Headers": "X-CSRF-Token",
        },
      });
      return;
    }
    expect(request.method()).toBe("DELETE");
    expect(request.headers()["x-csrf-token"]).toBe("logout-fixture-token");
    await context.clearCookies({ name: "eventhub_session" });
    await route.fulfill({ status: 204, headers });
  });
  await page.goto("/en/sign-in");
  await expect(page.getByRole("heading", { name: "Your account" })).toBeVisible();
  await page.getByRole("button", { name: "Sign out" }).click();
  await expect(page).toHaveURL(`${origin}/en`);
  await page.goto("/en/sign-in");
  await expect(page.getByRole("heading", { name: "Sign in" })).toBeVisible();
  await expect(page.getByText("Booking Fixture")).toHaveCount(0);
});
