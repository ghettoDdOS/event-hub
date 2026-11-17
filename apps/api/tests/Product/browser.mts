import assert from "node:assert/strict";
import { createHash } from "node:crypto";

import { chromium } from "playwright";

const port = process.env.HTTPS_PORT;
assert.ok(port, "HTTPS_PORT is required");
const observer = process.env.SSR_OBSERVER_URL;
assert.ok(observer, "SSR_OBSERVER_URL is required");
const web = `https://eventhub.example.test:${port}`;
const api = `https://api.eventhub.example.test:${port}`;
const cms = `https://cms.example.test:${port}`;
// Symfony randomizes the token mask on every call; check the format, not a previous value.
const csrfFormat = /\b[0-9a-f]{1,32}\.[A-Za-z0-9_-]{43}\.[A-Za-z0-9_-]+/;
function assertPublicHtml(html: string, sessions: string[]) {
  assert.ok(
    sessions.every((session) => !html.includes(session)),
    "SSR must not serialize session IDs",
  );
  assert.ok(!csrfFormat.test(html), "SSR must not serialize a randomized CSRF token");
}
const browser = await chromium.launch({
  args: ["--no-proxy-server", "--host-resolver-rules=MAP *.example.test 127.0.0.1"],
});
try {
  const context = await browser.newContext({ ignoreHTTPSErrors: true });
  const page = await context.newPage();
  let pageErrors = 0;
  page.on("pageerror", () => pageErrors++);
  const response = await page.goto(`${web}/en`);
  assert.ok(response);
  assert.equal(response.status(), 200, "real Web Docker runtime");
  await page.getByText("No existing session.", { exact: true }).waitFor();
  const results = await page.evaluate(
    async ({ api }) => {
      const call = async (path: string, options: RequestInit = {}) => {
        const response = await fetch(`${api}${path}`, {
          credentials: "include",
          ...options,
        });
        const body: unknown = await response.json();
        return { status: response.status, body };
      };
      const csrf = await call("/api/csrf");
      const missing = await call("/_test/session", { method: "POST" });
      const wrong = await call("/_test/session", {
        method: "POST",
        headers: { "X-CSRF-Token": "wrong" },
      });
      const before = await call("/_test/session");
      if (
        typeof csrf.body !== "object" ||
        csrf.body === null ||
        !("token" in csrf.body) ||
        typeof csrf.body.token !== "string"
      ) {
        throw new Error("Missing CSRF token");
      }
      const changed = await call("/_test/session", {
        method: "POST",
        headers: { "X-CSRF-Token": csrf.body.token },
      });
      const after = await call("/_test/session");
      return { csrf, missing, wrong, before, changed, after };
    },
    { api },
  );
  assert.equal(results.csrf.status, 200);
  assert.equal(results.missing.status, 403);
  assert.equal(results.wrong.status, 403);
  assert.deepEqual(results.before.body, { value: 0 });
  assert.equal(results.changed.status, 200);
  assert.deepEqual(results.after.body, { value: 1 });
  const cookies = await context.cookies(api);
  const session = cookies.find((cookie) => cookie.name === "eventhub_session");
  assert.ok(session);
  assert.equal(session.domain, ".eventhub.example.test");
  assert.equal(session.secure, true);
  assert.equal(session.httpOnly, true);
  assert.equal(session.sameSite, "Lax");
  assert.ok(!(await context.cookies(cms)).some((cookie) => cookie.name === session.name));

  const rendered = await page.goto(`${web}/en/technical`);
  assert.ok(rendered);
  assert.equal(rendered.status(), 200);
  assert.ok(rendered.headers()["cache-control"]?.includes("no-store"));
  assert.ok(!rendered.headers()["set-cookie"], "SSR must not forward upstream cookies");
  await page.getByText("CSRF context is available.", { exact: true }).waitFor();
  assertPublicHtml(await rendered.text(), [session.value]);

  await page.getByRole("textbox", { name: "Request ID", exact: true }).fill("integration-ready");
  const readiness = page.waitForResponse(
    (response) =>
      response.url() === `${api}/health/ready` &&
      response.request().headers()["x-request-id"] === "integration-ready",
  );
  await page.getByRole("button", { name: "Check API", exact: true }).click();
  assert.equal((await readiness).status(), 200);
  await page.getByRole("status").filter({ hasText: "API is ready." }).waitFor();

  const second = await browser.newContext({ ignoreHTTPSErrors: true });
  const secondPage = await second.newPage();
  secondPage.on("pageerror", () => pageErrors++);
  await secondPage.goto(`${web}/en/technical`);
  await secondPage.getByText("No existing session.", { exact: true }).waitFor();
  assert.ok(
    typeof results.csrf.body === "object" &&
      results.csrf.body !== null &&
      "token" in results.csrf.body &&
      typeof results.csrf.body.token === "string",
  );
  const firstToken = results.csrf.body.token;
  assert.ok(csrfFormat.test(firstToken), "acceptance must recognize the actual token format");
  assert.throws(() => assertPublicHtml(firstToken, []));
  const independent = await secondPage.evaluate(
    async ({ api, otherToken }) => {
      const csrf = await fetch(`${api}/api/csrf`, { credentials: "include" });
      const body: unknown = await csrf.json();
      if (
        typeof body !== "object" ||
        body === null ||
        !("token" in body) ||
        typeof body.token !== "string"
      )
        throw new Error("Missing second CSRF context");
      const rejected = await fetch(`${api}/_test/session`, {
        credentials: "include",
        method: "POST",
        headers: { "X-CSRF-Token": otherToken },
      });
      for (let count = 0; count < 2; count++) {
        const changed = await fetch(`${api}/_test/session`, {
          credentials: "include",
          method: "POST",
          headers: { "X-CSRF-Token": body.token },
        });
        if (changed.status !== 200) throw new Error("Second session write failed");
      }
      const value = await fetch(`${api}/_test/session`, { credentials: "include" });
      return { rejected: rejected.status, value: await value.json(), token: body.token };
    },
    { api, otherToken: firstToken },
  );
  assert.equal(independent.rejected, 403, "another session's CSRF token must be rejected");
  assert.deepEqual(independent.value, { value: 2 });
  assert.ok(csrfFormat.test(independent.token));
  assert.throws(() => assertPublicHtml(independent.token, []));
  const secondSession = (await second.cookies(api)).find((cookie) => cookie.name === session.name);
  assert.ok(secondSession && secondSession.value !== session.value, "sessions must be independent");
  for (const [currentPage, cookie] of [
    [page, session],
    [secondPage, secondSession],
  ] as const) {
    assert.equal((await fetch(`${observer}/_observer/records`, { method: "DELETE" })).status, 200);
    const response = await currentPage.reload();
    assert.ok(response);
    await currentPage.getByText("CSRF context is available.", { exact: true }).waitFor();
    assertPublicHtml(await response.text(), [session.value, secondSession.value]);
    const traced = await (await fetch(`${observer}/_observer/records`)).json();
    assert.equal(traced.length, 1);
    assert.equal(
      traced[0].session,
      createHash("sha256").update(`${cookie.name}=${cookie.value}`).digest("hex"),
      "each individual SSR must forward its own session",
    );
  }
  const reset = await fetch(`${observer}/_observer/records`, { method: "DELETE" });
  assert.equal(reset.status, 200);
  await context.addCookies([
    { name: "cms_private", value: "must-not-forward", url: web, secure: true },
  ]);
  const reloaded = await Promise.all([page.reload(), secondPage.reload()]);
  await Promise.all([
    page.getByText("CSRF context is available.", { exact: true }).waitFor(),
    secondPage.getByText("CSRF context is available.", { exact: true }).waitFor(),
  ]);
  for (const rendered of reloaded) {
    assert.ok(rendered);
    assertPublicHtml(await rendered.text(), [session.value, secondSession.value]);
  }
  const observations = await fetch(`${observer}/_observer/records`);
  assert.equal(observations.status, 200);
  const traced: {
    session: string;
    cookieNames: string[];
    status: number;
    instance: string | null;
  }[] = await observations.json();
  assert.equal(traced.length, 2, "each SSR request must reach the real API without shared cache");
  const expected = [session, secondSession].map((cookie) =>
    createHash("sha256").update(`${cookie.name}=${cookie.value}`).digest("hex"),
  );
  assert.deepEqual(traced.map((record) => record.session).sort(), expected.sort());
  for (const record of traced) {
    assert.deepEqual(
      record.cookieNames,
      ["eventhub_session"],
      "SSR must forward only the allowed cookie",
    );
    assert.equal(record.status, 200, "the real API must accept each SSR context");
  }
  const guest = await browser.newContext({ ignoreHTTPSErrors: true });
  const guestPage = await guest.newPage();
  await guestPage.goto(`${web}/en/technical`);
  await guestPage.getByText("No existing session.", { exact: true }).waitFor();
  assert.equal(
    (await (await fetch(`${observer}/_observer/records`)).json()).length,
    2,
    "guest SSR must not reuse a user's context or call the API",
  );
  await guest.close();
  assert.equal((await fetch(`${observer}/_observer/records`, { method: "DELETE" })).status, 200);
  for (let attempt = 0; attempt < 10; attempt++) {
    await page.reload();
    await page.getByText("CSRF context is available.", { exact: true }).waitFor();
  }
  const routed: typeof traced = await (await fetch(`${observer}/_observer/records`)).json();
  assert.equal(routed.length, 10);
  for (const record of routed) {
    assert.equal(
      record.session,
      createHash("sha256").update(`${session.name}=${session.value}`).digest("hex"),
    );
    assert.equal(record.status, 200);
    assert.ok(record.instance);
  }
  assert.equal(
    new Set(routed.map((record) => record.instance)).size,
    2,
    "SSR must use the same session through both API instances",
  );
  assert.ok(process.env.ACCEPTANCE_BROWSER_STATE);
  await context.storageState({ path: process.env.ACCEPTANCE_BROWSER_STATE });
  const firstValue = await page.evaluate(async (api) => {
    const response = await fetch(`${api}/_test/session`, { credentials: "include" });
    return response.json();
  }, api);
  assert.deepEqual(firstValue, { value: 1 });
  assert.equal(pageErrors, 0, "production Web must hydrate without page errors");
  await second.close();
  console.log(
    "Web form and request-scoped SSR passed against the real API with two independent sessions.",
  );

  // This is a cookie/CORS boundary probe, not a claim that CMS has been installed.
  const cmsNavigation = page.waitForRequest(
    (request) => request.isNavigationRequest() && request.url().startsWith(cms),
  );
  await page.goto(cms);
  const cmsHeaders = await (await cmsNavigation).allHeaders();
  assert.ok(!cmsHeaders.cookie?.includes("eventhub_session="));
  const denied = await page.evaluate(async (api) => {
    try {
      await fetch(`${api}/api/csrf`, { credentials: "include" });
      return false;
    } catch {
      return true;
    }
  }, api);
  assert.equal(denied, true, "CMS origin must not gain credentialed CORS access");
  console.log("Browser: real Web HTTPS, credentialed CORS, CSRF and cookie boundaries passed.");
  await context.close();
} finally {
  await browser.close();
}
