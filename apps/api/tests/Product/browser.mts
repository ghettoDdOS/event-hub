import assert from "node:assert/strict";

import { chromium } from "playwright";

const port = process.env.HTTPS_PORT;
assert.ok(port, "HTTPS_PORT is required");
const web = `https://eventhub.example.test:${port}`;
const api = `https://api.eventhub.example.test:${port}`;
const cms = `https://cms.example.test:${port}`;
const browser = await chromium.launch({
  args: ["--no-proxy-server", "--host-resolver-rules=MAP *.example.test 127.0.0.1"],
});
try {
  const context = await browser.newContext({ ignoreHTTPSErrors: true });
  const page = await context.newPage();
  const response = await page.goto(`${web}/en`);
  assert.ok(response);
  assert.equal(response.status(), 200, "real Web Docker runtime");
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
