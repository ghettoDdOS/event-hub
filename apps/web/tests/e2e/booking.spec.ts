import { expect, test, type BrowserContext } from "@playwright/test";

import {
  eventId,
  expiredOrder,
  fixtureOrder,
  freeOrder,
  gateway,
  heldOrder,
} from "../fixtures/orders";

const event = `/en/events/${eventId}`;
const booking = `${event}/booking`;
const order = (id: string) => `/en/orders/${id}`;

async function authenticate(context: BrowserContext, origin: string, value = "fixture-identity") {
  await context.addCookies([{ name: "eventhub_session", value, url: origin, httpOnly: true }]);
}

function headers(origin: string) {
  return {
    "Access-Control-Allow-Origin": origin,
    "Access-Control-Allow-Credentials": "true",
    "Access-Control-Expose-Headers": "X-Request-ID",
    "X-Request-ID": "fixture-booking",
    "Cache-Control": "no-store",
  };
}

test("a guest is sent to sign in without a booking request", async ({ page }) => {
  const commands: string[] = [];
  page.on("request", (req) => {
    if (req.method() === "POST") commands.push(req.url());
  });
  await page.goto(event);
  await page.getByRole("link", { name: "Book places" }).click();
  await expect(page.getByRole("heading", { name: "Sign in" })).toBeVisible();
  expect(new URL(page.url()).searchParams.get("returnTo")).toBe(event);
  expect(commands).toEqual([]);
});

test("book only a colleague, retry a lost response, confirm a new price and handle capacity refusal", async ({
  page,
  context,
  baseURL,
}) => {
  const shared = headers(baseURL!);
  const commands: {
    key: string | undefined;
    body: { confirmedPriceMinor: number; participants: { name: string; email: string }[] };
  }[] = [];
  await authenticate(context, baseURL!);
  await page.route("**/api/csrf", (route) =>
    route.fulfill({ json: { token: "fixture-csrf" }, headers: shared }),
  );
  await page.route("**/api/orders", async (route) => {
    const request = route.request();
    expect(request.method()).toBe("POST");
    commands.push({ key: request.headers()["idempotency-key"], body: request.postDataJSON() });
    if (commands.length === 1) return route.abort();
    const changed = commands.length === 2;
    await route.fulfill({
      status: 409,
      contentType: "application/problem+json",
      headers: shared,
      json: {
        type: "about:blank",
        title: "Booking conflict",
        status: 409,
        requestId: "fixture-booking",
        code: changed ? "PRICE_CHANGED" : "INSUFFICIENT_CAPACITY",
        ...(changed
          ? { currentPrice: { unitPriceMinor: 12500, totalMinor: 12500, currency: "RUB" } }
          : {}),
      },
    });
  });
  await page.goto(booking);
  const submit = page.getByRole("button", { name: "Book places" });
  const alert = page.getByRole("form").getByRole("alert");
  await submit.focus();
  await submit.press("Enter");
  await expect(page.getByLabel("Full name")).toBeFocused();
  await expect(page.getByLabel("Full name")).toHaveAttribute("aria-invalid", "true");
  expect(commands).toHaveLength(0);
  await page.getByLabel("Full name").fill("Fixture Colleague");
  await page.getByLabel("Email").fill("colleague@example.test");
  await submit.click();
  await expect(alert).toContainText("Could not complete");
  await submit.click();
  await expect(alert).toContainText("125");
  expect(commands[0].key).toBeTruthy();
  expect(commands[1]).toEqual(commands[0]);
  expect(commands[0].body.participants).toEqual([
    { name: "Fixture Colleague", email: "colleague@example.test" },
  ]);
  await expect(submit).toBeDisabled();
  await page.getByRole("button", { name: "Accept new price" }).click();
  expect(commands).toHaveLength(2);
  await submit.click();
  const refusal = alert.getByRole("paragraph");
  await expect(refusal).toContainText("No places were booked");
  await expect(refusal).toBeFocused();
  expect(commands[2].key).not.toBe(commands[0].key);
  expect(commands[2].body.confirmedPriceMinor).toBe(12500);
  await expect(page.getByLabel("Email")).toHaveValue("colleague@example.test");
  await expect(page).toHaveURL(booking);
});

test("owner can read free and expired orders but another account gets no private data", async ({
  page,
  context,
  baseURL,
  request,
}) => {
  await authenticate(context, baseURL!);
  await page.goto(order(freeOrder));
  await expect(page.getByText("Your booking is confirmed.")).toBeVisible();
  await expect(page.getByRole("link", { name: "Pay for booking" })).toHaveCount(0);
  await page.goto(order(expiredOrder));
  await expect(page.getByText("The reservation has expired.")).toBeVisible();
  await expect(page.getByRole("link", { name: "Pay for booking" })).toHaveCount(0);
  const foreign = await request.get(order(freeOrder), {
    headers: { Cookie: "eventhub_session=fixture-other" },
  });
  expect(foreign.status()).toBe(404);
  expect(await foreign.text()).not.toContain("Fixture Colleague");
  await authenticate(context, baseURL!, "expired");
  await page.route("**/api/csrf", (route) =>
    route.fulfill({ json: { token: "fixture-csrf" }, headers: headers(baseURL!) }),
  );
  await page.route("**/api/identity/session", async (route) => {
    expect(route.request().method()).toBe("POST");
    await authenticate(context, baseURL!);
    await route.fulfill({
      headers: headers(baseURL!),
      json: {
        account: {
          accountId: "32eb36dc-8d15-4858-a23a-c2ce2ca5a320",
          name: "Fixture Participant",
          emailVerified: true,
          roles: ["participant"],
          employee: false,
        },
        csrf: { token: "rotated" },
      },
    });
  });
  await page.goto(order(freeOrder));
  await expect(page.getByRole("heading", { name: "Sign in" })).toBeVisible();
  expect(new URL(page.url()).searchParams.get("returnTo")).toBe(order(freeOrder));
  await page.getByLabel("Email").fill("participant@example.test");
  await page.getByLabel("Password", { exact: true }).fill("example password");
  await page.getByRole("button", { name: "Sign in", exact: true }).click();
  await expect(page).toHaveURL(order(freeOrder));
  await expect(page.getByText("Fixture Colleague")).toBeVisible();
});

test("correct a server field error by keyboard and open a free order in Russian", async ({
  page,
  context,
  baseURL,
}, testInfo) => {
  const shared = headers(baseURL!);
  const { orderId, eventId, createdAt, serverNow, state, price } = fixtureOrder(
    freeOrder,
    "confirmed",
  );
  let submissions = 0;
  await authenticate(context, baseURL!);
  await page.route("**/api/csrf", (route) =>
    route.fulfill({ json: { token: "fixture-csrf" }, headers: shared }),
  );
  await page.route("**/api/orders", async (route) => {
    expect(route.request().postDataJSON().locale).toBe("ru");
    if (++submissions === 1) {
      return route.fulfill({
        status: 422,
        contentType: "application/problem+json",
        headers: shared,
        json: {
          type: "about:blank",
          title: "Validation failed",
          status: 422,
          requestId: "fixture-booking",
          code: "VALIDATION_FAILED",
          errors: { "participants[0].email": ["Invalid address"] },
        },
      });
    }
    return route.fulfill({
      status: 201,
      headers: shared,
      json: { orderId, eventId, createdAt, serverNow, state, price },
    });
  });
  await page.goto(`/ru/events/${eventId}/booking`);
  const name = page.getByLabel("Имя и фамилия");
  const email = page.getByLabel("Электронная почта");
  const submit = page.getByRole("button", { name: "Записаться" });
  await name.fill("Коллега");
  await email.fill("colleague@example.test");
  await submit.focus();
  await submit.press("Enter");
  await expect(email).toBeFocused();
  await expect(email).toHaveAccessibleDescription(/Проверьте адрес/);
  await expect(name).toHaveValue("Коллега");
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    page.viewportSize()!.width,
  );
  await page.screenshot({ path: testInfo.outputPath("booking-field-error.png") });
  await email.fill("another@example.test");
  await page.keyboard.press("Enter");
  await expect(page).toHaveURL(`/ru/orders/${freeOrder}`);
  await expect(page.getByRole("status")).toContainText("Запись подтверждена.");
  await expect(page.getByRole("link", { name: "Оплатить заказ" })).toHaveCount(0);
});

test("returning from the gateway waits for the real order status", async ({
  page,
  context,
  baseURL,
}) => {
  await authenticate(context, baseURL!);
  await page.route(gateway, (route) =>
    route.fulfill({ status: 302, headers: { Location: new URL(order(heldOrder), baseURL!).href } }),
  );
  await page.route(`**/api/orders/${heldOrder}`, (route) =>
    route.fulfill({ headers: headers(baseURL!), json: fixtureOrder(heldOrder, "confirmed") }),
  );
  await page.goto(order(heldOrder));
  await page.getByRole("link", { name: "Pay for booking" }).click();
  const status = page.getByRole("status");
  const summary = status.getByRole("paragraph");
  await expect(summary).toHaveText("Waiting for payment confirmation.");
  const region = await status.elementHandle();
  await page.getByRole("button", { name: "Check status" }).click();
  await expect(summary).toHaveText("Your booking is confirmed.");
  expect(await region?.evaluate((node) => node.isConnected)).toBe(true);
});
