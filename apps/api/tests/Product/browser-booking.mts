import assert from "node:assert/strict";

import { chromium } from "playwright";

const { HTTPS_PORT: port, ACCEPTANCE_ACCOUNT_PASSWORD: password } = process.env;
assert.ok(port && password, "isolated HTTPS credentials are required");
const web = `https://eventhub.example.test:${port}`;
const api = `https://api.eventhub.example.test:${port}`;
const eventId = "00000000-0000-4000-8000-000000000003";
const browser = await chromium.launch({ args: ["--no-proxy-server"] });
try {
  const context = await browser.newContext({ ignoreHTTPSErrors: true });
  const page = await context.newPage();
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(error.message));

  await page.goto(`${web}/en/events/${eventId}`);
  await page.getByRole("link", { name: "Book for myself", exact: true }).click();
  await page.getByRole("heading", { name: "Sign in", exact: true }).waitFor();
  assert.equal(new URL(page.url()).searchParams.get("next"), `/en/events/${eventId}/book/self`);
  await page
    .getByRole("textbox", { name: "Email address", exact: true })
    .fill("https-booking@example.test");
  await page.getByLabel("Password", { exact: true }).fill(password);
  await page.getByRole("button", { name: "Sign in", exact: true }).click();
  await page.waitForURL(`${web}/en/events/${eventId}/book/self`);
  await page.getByText("https-booking@example.test", { exact: true }).waitFor();
  assert.equal(
    await page.getByRole("textbox").count(),
    0,
    "self booking has no participant inputs",
  );
  await page.getByRole("button", { name: "Place order", exact: true }).click();
  await page.waitForURL(`${web}/en/orders/*`);
  await page.getByRole("status").filter({ hasText: "Places reserved." }).waitFor();
  const selfId = new URL(page.url()).pathname.split("/").at(-1);
  const self = await page.evaluate(async (url) => {
    const response = await fetch(url, { credentials: "include" });
    if (!response.ok) throw new Error("Cannot read the created order");
    return response.json();
  }, `${api}/api/orders/${selfId}`);
  assert.equal(self.state.status, "held");
  assert.equal(self.participants.length, 1);
  assert.equal(self.participants[0].name, "HTTPS probe");
  assert.equal(self.participants[0].email, "https-booking@example.test");
  await page.reload();
  await page.getByRole("status").filter({ hasText: "Places reserved." }).waitFor();
  console.log(
    "Booking UI: guest, real HTTPS sign-in, profile-only paid self booking and reload passed.",
  );

  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(`${web}/ru/events/${eventId}`);
  await page.getByRole("link", { name: "Записать группу", exact: true }).click();
  await page.getByRole("textbox", { name: "Имя 1", exact: true }).fill("First colleague");
  await page
    .getByRole("textbox", { name: "Электронная почта 1", exact: true })
    .fill("https-ui-first@example.test");
  await page.getByRole("button", { name: "Добавить участника", exact: true }).click();
  await page.getByRole("textbox", { name: "Имя 2", exact: true }).fill("Second colleague");
  await page
    .getByRole("textbox", { name: "Электронная почта 2", exact: true })
    .fill("https-ui-second@example.test");
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
  await page.getByRole("button", { name: "Создать заказ", exact: true }).click();
  await page.waitForURL(`${web}/ru/orders/*`);
  await page.getByRole("status").filter({ hasText: "Места забронированы." }).waitFor();
  const groupId = new URL(page.url()).pathname.split("/").at(-1);
  assert.notEqual(groupId, selfId);
  const group = await page.evaluate(async (url) => {
    const response = await fetch(url, { credentials: "include" });
    if (!response.ok) throw new Error("Cannot read the created group order");
    return response.json();
  }, `${api}/api/orders/${groupId}`);
  assert.equal(group.state.status, "held");
  assert.equal(group.price.totalMinor, 39800);
  assert.deepEqual(
    group.participants.map((participant: { email: string }) => participant.email).sort(),
    ["https-ui-first@example.test", "https-ui-second@example.test"],
  );
  assert.deepEqual(errors, [], "the real UI journey has no uncaught browser errors");
  console.log("Booking UI: mobile RU group of two colleagues without an owner seat passed.");
  await context.close();
} finally {
  await browser.close();
}
