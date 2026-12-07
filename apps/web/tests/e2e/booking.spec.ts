import { expect, test } from "@playwright/test";

const eventId = "75b71339-59e8-4e75-b86b-50c559d532fe";
const orderId = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";
const paidId = "68362dac-f3a5-4060-b062-a692f736143f";
const expiredId = "cd472c7e-a001-432b-96d0-9e4ed4ffb6a2";

test("sends a guest to sign-in without reserving any places", async ({ page }) => {
  let commands = 0;
  page.on("request", (request) => {
    if (request.method() === "POST" && request.url().endsWith("/api/orders")) commands++;
  });
  await page.goto(`/en/events/${eventId}`);
  await page.getByRole("link", { name: "Book for myself", exact: true }).click();
  await expect(page.getByRole("heading", { name: "Sign in", exact: true })).toBeVisible();
  expect(new URL(page.url()).searchParams.get("next")).toBe(`/en/events/${eventId}/book/self`);
  expect(commands).toBe(0);
});

test("books from the profile without inputs and shows the free result", async ({
  page,
  context,
  baseURL,
}) => {
  await context.addCookies([{ name: "eventhub_session", value: "booking-account", url: baseURL! }]);
  const headers = {
    "Access-Control-Allow-Origin": new URL(baseURL!).origin,
    "Access-Control-Allow-Credentials": "true",
    "Access-Control-Allow-Headers": "Content-Type, X-CSRF-Token, Idempotency-Key",
    "Access-Control-Allow-Methods": "GET, POST",
    "Access-Control-Expose-Headers": "X-Request-ID",
    "Cache-Control": "no-store",
    "X-Request-ID": "booking-e2e",
  };
  await context.route("**/api/identity/session", (route) =>
    route.fulfill({
      headers,
      json: {
        account: {
          accountId: orderId,
          name: "Booking Fixture",
          emailVerified: true,
          roles: ["participant"],
          employee: false,
        },
        email: "private-profile@example.test",
        csrf: { token: "fixture-token" },
      },
    }),
  );
  await context.route("**/api/csrf", (route) =>
    route.fulfill({ headers, json: { token: "fixture-token" } }),
  );
  await context.route("**/api/orders", async (route) => {
    if (route.request().method() === "OPTIONS") {
      await route.fulfill({ status: 204, headers });
      return;
    }
    expect(route.request().postDataJSON()).toEqual({
      eventId,
      locale: "en",
      confirmedPriceMinor: 0,
      participants: [{ name: "Booking Fixture", email: "private-profile@example.test" }],
    });
    expect(route.request().headers()["idempotency-key"]).toBeTruthy();
    await route.fulfill({
      status: 201,
      headers,
      json: {
        orderId,
        eventId,
        createdAt: "2026-12-01T10:00:00Z",
        serverNow: "2026-12-01T10:00:00Z",
        state: { status: "confirmed" },
        price: { unitPriceMinor: 0, totalMinor: 0, currency: "RUB" },
      },
    });
  });
  const response = await page.goto(`/en/events/${eventId}/book/self`);
  expect(response?.headers()["cache-control"]).toContain("no-store");
  expect(await response?.text()).not.toContain("private-profile@example.test");
  await expect(page.getByText("Booking Fixture")).toBeVisible();
  await expect(page.getByRole("textbox")).toHaveCount(0);
  await page.screenshot({
    path: `/tmp/eventhub-self-${test.info().project.name}.png`,
    fullPage: true,
  });
  await page.getByRole("button", { name: "Confirm registration", exact: true }).click();
  await expect(page).toHaveURL(`${baseURL}/en/orders/${orderId}`);
  await expect(page.getByRole("status")).toContainText("Registration confirmed");
  await expect(page.getByRole("link", { name: /^Pay/ })).toHaveCount(0);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(
    true,
  );
});

test("keeps group entry separate and preserves the route when switching language", async ({
  page,
  context,
  baseURL,
}) => {
  await context.addCookies([{ name: "eventhub_session", value: "booking-account", url: baseURL! }]);
  await page.goto(`/ru/events/${eventId}/book/group`);
  await expect(page.getByRole("heading", { name: "Записать группу", exact: true })).toBeVisible();
  await page.getByRole("textbox", { name: "Имя 1", exact: true }).fill("Коллега");
  await page
    .getByRole("textbox", { name: "Электронная почта 1", exact: true })
    .fill("colleague@example.test");
  await page.screenshot({
    path: `/tmp/eventhub-group-${test.info().project.name}.png`,
    fullPage: true,
  });
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(
    true,
  );
  await page.getByRole("link", { name: "English", exact: true }).click();
  await expect(page).toHaveURL(`${baseURL}/en/events/${eventId}/book/group`);
});

test("does not mistake a payment return for success and shows expiry without a pay action", async ({
  page,
  context,
  baseURL,
}) => {
  await context.addCookies([{ name: "eventhub_session", value: "booking-account", url: baseURL! }]);
  await page.goto(`/ru/orders/${paidId}?paid=true`);
  await expect(page.getByRole("status").filter({ hasText: "Места забронированы" })).toBeVisible();
  await expect(page.getByText("Запись подтверждена", { exact: true })).toHaveCount(0);
  await page.goto(`/ru/orders/${expiredId}`);
  await expect(page.getByRole("status")).toContainText("Срок брони истёк");
  await expect(page.getByRole("link", { name: /^Оплатить/ })).toHaveCount(0);
});

test.describe("reservation deadline on a browser in another time zone", () => {
  test.use({ timezoneId: "Asia/Tokyo" });

  test("hydrates the expired order with the same labelled timestamp as the server", async ({
    page,
    context,
    baseURL,
  }) => {
    const errors: string[] = [];
    page.on("pageerror", (error) => errors.push(error.message));
    await context.addCookies([
      { name: "eventhub_session", value: "booking-account", url: baseURL! },
    ]);
    await page.goto(`/en/orders/${expiredId}`);
    await page.waitForLoadState("networkidle");
    await expect(page.getByRole("status")).toContainText("The reservation has expired.");
    expect(errors).toEqual([]);
    await expect(page.locator("time")).toHaveAttribute("datetime", "2026-12-01T10:15:00Z");
    await expect(page.locator("time")).toHaveText(/10:15 AM (?:UTC|GMT)/);
  });
});

test("protects the order from another account and retains its destination for a guest", async ({
  page,
  context,
  baseURL,
}) => {
  await page.goto(`/en/orders/${orderId}`);
  await expect(page.getByRole("heading", { name: "Sign in", exact: true })).toBeVisible();
  expect(new URL(page.url()).searchParams.get("next")).toBe(`/en/orders/${orderId}`);
  await context.addCookies([{ name: "eventhub_session", value: "another-account", url: baseURL! }]);
  const response = await page.goto(`/en/orders/${orderId}`);
  expect(response?.status()).toBe(404);
  expect(await response?.text()).not.toContain("private-profile@example.test");
});

test("refreshes a held order to confirmed only after the API confirms it", async ({
  page,
  context,
  baseURL,
}) => {
  await context.addCookies([{ name: "eventhub_session", value: "booking-account", url: baseURL! }]);
  const headers = {
    "Access-Control-Allow-Origin": new URL(baseURL!).origin,
    "Access-Control-Allow-Credentials": "true",
    "Access-Control-Expose-Headers": "X-Request-ID",
    "Cache-Control": "no-store",
    "X-Request-ID": "delayed-order",
  };
  let confirmed = false;
  await context.route(`**/api/orders/${paidId}`, (route) =>
    route.fulfill({
      headers,
      json: {
        orderId: paidId,
        eventId,
        createdAt: "2026-12-01T10:00:00Z",
        serverNow: "2026-12-01T10:01:00Z",
        eventStartsAt: "2026-12-02T21:30:00Z",
        state: confirmed
          ? { status: "confirmed" }
          : { status: "held", holdExpiresAt: "2026-12-01T10:15:00Z" },
        price: { unitPriceMinor: 120000, totalMinor: 120000, currency: "RUB" },
        allowedActions: [],
        participants: [
          {
            registrationId: orderId,
            name: "Booking Fixture",
            email: "private-profile@example.test",
            allowedActions: [],
          },
        ],
      },
    }),
  );
  await context.route(`**/api/orders/${paidId}/payment`, (route) =>
    route.fulfill({
      headers,
      json: {
        orderId: paidId,
        serverNow: "2026-12-01T10:01:00Z",
        holdExpiresAt: "2026-12-01T10:15:00Z",
        state: { status: "reconciling" },
      },
    }),
  );
  await page.goto(`/en/orders/${paidId}?paid=true`);
  await expect(page.getByText("Waiting for payment confirmation.", { exact: true })).toBeVisible();
  await expect(page.getByText("Registration confirmed", { exact: true })).toHaveCount(0);
  confirmed = true;
  await page.getByRole("button", { name: "Check status", exact: true }).click();
  await expect(page.getByText("Registration confirmed", { exact: true })).toBeVisible();
  await expect(page.getByRole("link", { name: /^Pay/ })).toHaveCount(0);
});
