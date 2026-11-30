import assert from "node:assert/strict";

import { chromium, type Page } from "playwright";

const { HTTPS_PORT: port, ACCEPTANCE_ACCOUNT_PASSWORD: password } = process.env;
assert.ok(port && password, "isolated HTTPS credentials are required");
const web = `https://eventhub.example.test:${port}`;
const api = `https://api.eventhub.example.test:${port}`;
const eventId = "00000000-0000-4000-8000-000000000003";
const hiddenId = "00000000-0000-4000-8000-000000000004";
const missingId = "00000000-0000-4000-8000-000000000099";
const availability = `${api}/api/events/${eventId}/availability`;
const hiddenTitle = "Restricted HTTPS programme";
const browser = await chromium.launch({ args: ["--no-proxy-server"] });

async function login(page: Page, account: string) {
  assert.equal((await page.goto(`${web}/en/technical`))?.status(), 200);
  const result = await page.evaluate(
    async ({ api, email, password }) => {
      const csrf = await fetch(`${api}/api/csrf`, { credentials: "include" });
      const { token } = await csrf.json();
      const response = await fetch(`${api}/api/identity/session`, {
        method: "POST",
        credentials: "include",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": token },
        body: JSON.stringify({ email, password }),
      });
      return { status: response.status, csrf: (await response.json()).csrf?.token as string };
    },
    { api, email: `https-${account}@example.test`, password },
  );
  assert.equal(result.status, 200, `login for ${account}`);
  assert.ok(result.csrf);
  return result.csrf;
}

try {
  const serverRender = await browser.newContext({
    javaScriptEnabled: false,
    ignoreHTTPSErrors: true,
  });
  const raw = await serverRender.newPage();
  for (const [locale, title, withdrawn] of [
    ["ru", "Название", "Закрытая программа HTTPS"],
    ["en", "Title", hiddenTitle],
  ]) {
    const catalog = await raw.goto(`${web}/${locale}`);
    assert.equal(catalog?.status(), 200);
    await raw.getByRole("link", { name: title, exact: true }).waitFor();
    assert.ok(!(await catalog.text()).includes(withdrawn), `public ${locale} catalog`);
    assert.equal(
      await raw.locator('meta[property="og:url"]').getAttribute("content"),
      `${web}/${locale}`,
    );
    assert.equal((await raw.goto(`${web}/${locale}/events/${eventId}`))?.status(), 200);
    await raw.getByRole("heading", { level: 1, name: title, exact: true }).waitFor();
    assert.equal(await raw.locator('meta[property="og:title"]').getAttribute("content"), title);
    assert.ok(await raw.locator('meta[property="og:description"]').getAttribute("content"));
    assert.equal((await raw.goto(`${web}/${locale}/events/${missingId}`))?.status(), 404);
  }
  await serverRender.close();
  console.log("Catalog: real Symfony-backed RU/EN HTML, public metadata and unknown 404 passed.");

  const owner = await browser.newContext({ ignoreHTTPSErrors: true });
  const buyer = await owner.newPage();
  const csrf = await login(buyer, "booking");
  const guest = await browser.newContext({ ignoreHTTPSErrors: true });
  const viewer = await guest.newPage();
  const mutations: string[] = [];
  viewer.on("request", (request) => {
    if (request.url().startsWith(`${api}/`) && request.method() !== "GET") {
      mutations.push(request.method());
    }
  });
  assert.equal((await viewer.goto(`${web}/en/events/${eventId}`))?.status(), 200);
  await viewer.getByText("Places remaining: 25", { exact: true }).waitFor();
  const poll = await viewer.waitForResponse(
    (response) => response.url().startsWith(availability) && response.request().method() === "GET",
    { timeout: 12_000 },
  );
  assert.equal(poll.status(), 200);
  assert.equal((await poll.json()).remainingPlaces, 25);
  const status = await buyer.evaluate(
    async ({ api, eventId, csrf }) => {
      const response = await fetch(`${api}/api/orders`, {
        method: "POST",
        credentials: "include",
        headers: {
          "Content-Type": "application/json",
          "X-CSRF-Token": csrf,
          "Idempotency-Key": "https-catalog-place",
        },
        body: JSON.stringify({
          eventId,
          confirmedPriceMinor: 19900,
          participants: [{ name: "Catalog probe", email: "https-catalog-probe@example.test" }],
        }),
      });
      return response.status;
    },
    { api, eventId, csrf },
  );
  assert.equal(status, 201);
  await viewer.getByText("Places remaining: 24", { exact: true }).waitFor({ timeout: 12_000 });
  assert.deepEqual(mutations, [], "reading never changes booking state");
  console.log("Catalog: a direct browser poll reflected a real Booking order (25 → 24).");

  const hidden = `${web}/en/events/${hiddenId}`;
  for (const [role, allowed] of [
    ["booking", true],
    ["attendee", true],
    ["cancelled", false],
    ["guest", false],
  ] as const) {
    const context =
      role === "booking"
        ? owner
        : role === "guest"
          ? guest
          : await browser.newContext({ ignoreHTTPSErrors: true });
    const page = await context.newPage();
    if (role === "attendee" || role === "cancelled") await login(page, role);
    else await page.goto(`${web}/en/technical`);
    const wire = await page.evaluate(async (url) => {
      const response = await fetch(url, { credentials: "include" });
      const { visibility, code } = (await response.json()) as {
        visibility?: string;
        code?: string;
      };
      return { status: response.status, visibility, code };
    }, `${api}/api/events/${hiddenId}?locale=en`);
    assert.deepEqual(
      wire,
      { status: 200, visibility: allowed ? "full" : "withdrawn", code: undefined },
      `${role}: Symfony visibility`,
    );
    const response = await page.goto(hidden);
    assert.equal(response?.status(), 200, role);
    assert.match(response.headers()["cache-control"] ?? "", /no-store/);
    assert.ok(!(await response.headerValue("set-cookie"))?.includes("eventhub_session="));
    assert.equal(
      await page.getByRole("heading", { level: 1 }).textContent(),
      allowed ? hiddenTitle : "Event withdrawn",
      `${role}: SSR visibility`,
    );
    assert.match(
      (await page.locator('meta[name="robots"]').getAttribute("content")) ?? "",
      /noindex/,
    );
    assert.equal(await page.locator('meta[property^="og:"]').count(), 0);
    assert.equal((await response.text()).includes(hiddenTitle), allowed, `${role}: hidden HTML`);
    await context.close();
  }
  console.log(
    "Catalog: same HTTPS proxy isolated owner without a seat, attendee, cancelled attendee and guest.",
  );
} finally {
  await browser.close();
}
