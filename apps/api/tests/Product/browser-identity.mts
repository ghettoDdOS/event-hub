import assert from "node:assert/strict";

import { chromium } from "playwright";

const { HTTPS_PORT: port, ACCEPTANCE_ACCOUNT_PASSWORD: password } = process.env;
assert.ok(port && password, "isolated HTTPS credentials are required");
const web = `https://eventhub.example.test:${port}`;
const api = `https://api.eventhub.example.test:${port}`;
const browser = await chromium.launch({ args: ["--no-proxy-server"] });
try {
  const context = await browser.newContext({ ignoreHTTPSErrors: true });
  const page = await context.newPage();
  assert.equal((await page.goto(`${web}/en/technical`))?.status(), 200);
  const oldToken = await page.evaluate(async (origin) => {
    const response = await fetch(`${origin}/api/csrf`, { credentials: "include" });
    return (await response.json()).token as string;
  }, api);
  const anonymous = (await context.cookies(api)).find(
    (cookie) => cookie.name === "eventhub_session",
  );
  assert.ok(anonymous && oldToken);

  const login = await page.evaluate(
    async ({ api, password, csrf }) => {
      const response = await fetch(`${api}/api/identity/session`, {
        method: "POST",
        credentials: "include",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
        body: JSON.stringify({ email: "https-booking@example.test", password }),
      });
      return { status: response.status, token: (await response.json()).csrf?.token as string };
    },
    { api, password, csrf: oldToken },
  );
  assert.equal(login.status, 200);
  const authenticated = (await context.cookies(api)).find(
    (cookie) => cookie.name === "eventhub_session",
  );
  assert.ok(authenticated && authenticated.value !== anonymous.value, "login rotates the session");
  assert.ok(authenticated.secure && authenticated.httpOnly && authenticated.sameSite === "Lax");
  assert.ok(login.token && login.token !== oldToken, "login provides a fresh CSRF token");

  // Playwright's page response events omit Chromium's internal CORS preflights.
  const network = await context.newCDPSession(page);
  await network.send("Network.enable");
  const optionsIds = new Set<string>();
  const preflights: { status: number; headers: Record<string, string> }[] = [];
  network.on("Network.requestWillBeSent", ({ requestId, request }) => {
    if (request.method === "OPTIONS" && request.url === `${api}/api/orders`) {
      optionsIds.add(requestId);
    }
  });
  network.on("Network.responseReceived", ({ requestId, response }) => {
    if (optionsIds.has(requestId)) {
      preflights.push({
        status: response.status,
        headers: Object.fromEntries(
          Object.entries(response.headers).map(([name, value]) => [
            name.toLowerCase(),
            String(value),
          ]),
        ),
      });
    }
  });
  const orders = await page.evaluate(
    async ({ api, previous, current }) => {
      const command = (token: string) =>
        fetch(`${api}/api/orders`, {
          method: "POST",
          credentials: "include",
          headers: {
            "Content-Type": "application/json",
            "X-CSRF-Token": token,
            "Idempotency-Key": "https-booking-probe",
          },
          body: JSON.stringify({
            eventId: "00000000-0000-4000-8000-000000000003",
            confirmedPriceMinor: 19900,
            participants: [{ name: "Participant", email: "https-attendee@example.test" }],
          }),
        });
      const rejected = await command(previous);
      const accepted = await command(current);
      const replay = await command(current);
      const acceptedBody = await accepted.json();
      const replayBody = await replay.json();
      return {
        rejected: rejected.status,
        accepted: accepted.status,
        replay: replay.status,
        orderPresent: typeof acceptedBody.orderId === "string",
        same: JSON.stringify(acceptedBody) === JSON.stringify(replayBody),
      };
    },
    { api, previous: oldToken, current: login.token },
  );
  await network.detach();
  const options = preflights[0];
  assert.ok(options, "Chromium sent a booking OPTIONS request and received a response");
  assert.ok(options.status >= 200 && options.status < 300, "booking OPTIONS was accepted");
  const { headers } = options;
  assert.equal(headers["access-control-allow-origin"], web);
  assert.equal(headers["access-control-allow-credentials"], "true");
  assert.ok(headers["access-control-allow-headers"]?.toLowerCase().includes("idempotency-key"));
  assert.deepEqual(orders, {
    rejected: 403,
    accepted: 201,
    replay: 201,
    orderPresent: true,
    same: true,
  });

  const technical = await page.goto(`${web}/en/technical`);
  assert.ok(technical && technical.ok());
  await page.getByText("CSRF context is available.", { exact: true }).waitFor();
  const html = await technical.text();
  assert.ok(
    [password, oldToken, login.token, anonymous.value, authenticated.value].every(
      (secret) => !html.includes(secret),
    ),
    "SSR must not serialize authentication inputs",
  );
  console.log("Browser: real HTTPS Identity rotation, CSRF, booking preflight and replay passed.");
  await context.close();
} finally {
  await browser.close();
}
