import { expect, test } from "@playwright/test";

const published = "75b71339-59e8-4e75-b86b-50c559d532fe";
const another = "68362dac-f3a5-4060-b062-a692f736143f";
const hidden = "cd472c7e-a001-432b-96d0-9e4ed4ffb6a2";
const missing = "db3a14d6-b19f-4672-8b6a-4433b27d8f97";
const broken = "ba74bcee-ea11-4ebe-ba63-90feb051501c";

test("ships localized catalog and event metadata in the initial document", async ({ request }) => {
  for (const locale of ["ru", "en"]) {
    const title = locale === "ru" ? "Инженерный практикум" : "Engineering workshop";
    const query = `?q=${encodeURIComponent(locale === "ru" ? "Практикум" : "workshop")}`;
    for (const path of [`/${locale}${query}`, `/${locale}/events/${published}`]) {
      const response = await request.get(path, { headers: { "User-Agent": "TelegramBot" } });
      expect(response.status()).toBe(200);
      const html = await response.text();
      expect(html).toContain(`<html lang="${locale}">`);
      expect(html).toContain(title);
      const head = html.split("</head>")[0];
      expect(head).toContain('property="og:description"');
      expect(head).toContain('property="og:image" content="https://eventhub.example.test/');
      expect(head).toContain(`property="og:url" content="https://eventhub.example.test${path}"`);
      expect(head).not.toContain("remainingPlaces");
    }
  }
});

test("isolates hidden content, returns real 404 and does not turn upstream failure into missing", async ({
  request,
}) => {
  const path = `/en/events/${hidden}`;
  const personal = await request.get(path, {
    headers: { Cookie: "eventhub_session=fixture-access; other=never-forward" },
  });
  expect(personal.status()).toBe(200);
  expect(personal.headers()["cache-control"]).toContain("no-store");
  expect(await personal.text()).toContain("Private workshop");
  expect((await personal.text()).split("</head>")[0]).not.toContain("Private workshop");
  const guest = await request.get(path);
  expect(guest.status()).toBe(200);
  const html = await guest.text();
  expect(html).toContain("Event withdrawn");
  expect(html).toContain("noindex");
  expect(html).not.toContain("Private workshop");
  expect(html).not.toContain('property="og:image"');
  expect((await request.get(`/en/events/${missing}`)).status()).toBe(404);
  const failure = await request.get(`/en/events/${broken}`);
  expect(failure.status()).not.toBe(404);
  expect(await failure.text()).toContain("Event could not be loaded");
});

test("keeps the cursor out of shareable URLs and restarts after a generation change", async ({
  page,
}) => {
  await page.goto("/en?q=all&pageSize=1");
  await expect(page.getByRole("link", { name: "Engineering workshop" })).toBeVisible();
  await page.getByRole("button", { name: "Next page" }).click();
  await expect(page.getByRole("link", { name: "Design workshop" })).toBeVisible();
  await expect(page.getByRole("link", { name: "Engineering workshop" })).toHaveCount(0);
  await expect(page).toHaveURL(/\/en\?q=all&pageSize=1$/);
  await page.getByRole("link", { name: "Русский" }).click();
  await expect(page.getByRole("link", { name: "Инженерный практикум" })).toBeVisible();
  await page.reload();
  await expect(page).toHaveURL(/\/ru\?q=all&pageSize=1$/);
  await page.goto("/en?q=restart&pageSize=1");
  await page.getByRole("button", { name: "Next page" }).click();
  await expect(page.getByRole("status")).toContainText("The schedule has changed");
  await expect(page.getByRole("link", { name: "Engineering workshop" })).toBeVisible();
  await page.goto("/en?cityId=invalid");
  await expect(page.getByRole("status")).toContainText("Some filters are invalid");
  await page.getByRole("button", { name: "Clear filters" }).click();
  await expect(page).toHaveURL(/\/en$/);
});

test("applies city, topic and venue-local date filters and returns from the event", async ({
  page,
}, testInfo) => {
  await page.goto("/en");
  const city = page.getByRole("combobox", { name: "City" });
  await city.click();
  await page.getByRole("option", { name: "Moscow" }).click();
  await expect(page).toHaveURL(/cityId=/);
  const topic = page.getByRole("combobox", { name: "Topic" });
  await topic.click();
  await page.getByRole("option", { name: "Engineering" }).click();
  await expect(page).toHaveURL(/topicId=/);
  await page.getByRole("button", { name: "Dates Any dates" }).click();
  await page.getByLabel("From", { exact: true }).fill("2026-12-03");
  await page.getByLabel("To", { exact: true }).fill("2026-12-03");
  await page.getByRole("button", { name: "Apply dates" }).click();
  await expect(page).toHaveURL(/fromDate=2026-12-03&toDate=2026-12-03$/);
  const listing = page.url();
  const link = page.getByRole("link", { name: "Engineering workshop" });
  await expect(link).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    page.viewportSize()!.width,
  );
  await page.screenshot({ path: testInfo.outputPath("catalog.png"), fullPage: true });
  await link.click();
  await expect(page.getByRole("heading", { name: "Engineering workshop" })).toBeVisible();
  await expect(page.getByText(/December 3, 2026.*00:30/)).toBeVisible();
  await page.screenshot({ path: testInfo.outputPath("detail.png"), fullPage: true });
  await page.getByRole("link", { name: "Back to calendar" }).click();
  await expect(page).toHaveURL(listing);
  await expect(link).toBeVisible();
});

test("polls availability every five seconds and recovers from an upstream error", async ({
  page,
  baseURL,
}) => {
  await page.clock.install();
  const states = ["notOpen", "open", "soldOut", "closed", "error", "open"];
  const outgoing: string[] = [];
  await page.route(`**/api/events/${published}/availability`, async (route) => {
    const request = route.request();
    outgoing.push(request.method());
    const state = states[outgoing.length - 1];
    const headers = {
      "Access-Control-Allow-Origin": new URL(baseURL!).origin,
      "Access-Control-Allow-Credentials": "true",
      "Access-Control-Expose-Headers": "X-Request-ID",
      "X-Request-ID": "availability-fixture",
      "Cache-Control": "no-store",
    };
    if (state === "error") {
      await route.fulfill({
        status: 503,
        contentType: "application/problem+json",
        headers,
        body: JSON.stringify({
          type: "about:blank",
          title: "Internal",
          status: 503,
          code: "CATALOG_UNAVAILABLE",
          requestId: "availability-fixture",
        }),
      });
      return;
    }
    await route.fulfill({
      headers,
      json: {
        visibility: "full",
        eventId: published,
        timeZone: "Europe/Moscow",
        startsAt: "2026-12-02T21:30:00Z",
        registrationOpensAt: "2026-11-21T18:00:00Z",
        registrationClosesAt: "2026-12-02T21:30:00Z",
        serverNow: "2026-11-27T17:00:00Z",
        registrationState: state,
        remainingPlaces: state === "soldOut" ? 0 : 2,
      },
    });
  });
  await page.goto(`/en/events/${published}`);
  await expect(page.getByRole("status")).toContainText("Places remaining: 3");
  await page.clock.runFor(4000);
  expect(outgoing).toEqual([]);
  for (const message of [
    "Registration not open yet",
    "Places remaining: 2",
    "Fully booked",
    "Registration closed",
    "Current availability is unavailable",
    "Places remaining: 2",
  ]) {
    await page.clock.runFor(5000);
    await expect(page.getByRole("status")).toContainText(message);
  }
  expect(outgoing).toEqual(Array(6).fill("GET"));
  await page.goto(`/en/events/${another}`);
  await expect(page.getByRole("status")).toContainText("Places remaining: 3");
});

test("refreshes on visibility restore and aborts in-flight availability when leaving", async ({
  page,
}) => {
  await page.clock.install();
  let release!: () => void;
  const hold = new Promise<void>((resolve) => {
    release = resolve;
  });
  await page.route(`**/api/events/${published}/availability`, async (route) => {
    await hold;
    await route.abort().catch(() => {});
  });
  const urlMatches = (url: string) => url.endsWith(`/api/events/${published}/availability`);
  await page.goto(`/en/events/${published}`);
  await expect(page.getByRole("status")).toContainText("Places remaining: 3");
  const poll = page.waitForRequest((request) => urlMatches(request.url()));
  await page.evaluate(() => document.dispatchEvent(new Event("visibilitychange")));
  await poll;
  const cancelled = page.waitForEvent("requestfailed", (request) => urlMatches(request.url()));
  try {
    await page.getByRole("link", { name: "Back to calendar" }).click();
    expect((await cancelled).failure()?.errorText).toMatch(/ABORTED/);
    await expect(page.getByRole("heading", { name: "Events calendar" })).toBeVisible();
  } finally {
    release();
  }
});
