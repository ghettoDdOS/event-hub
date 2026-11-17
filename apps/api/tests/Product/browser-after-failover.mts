import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { chmod } from "node:fs/promises";

import { chromium } from "playwright";

const {
  HTTPS_PORT: port,
  SSR_OBSERVER_URL: observer,
  ACCEPTANCE_BROWSER_STATE: state,
} = process.env;
assert.ok(port && observer && state);
await chmod(state, 0o600);
const web = `https://eventhub.example.test:${port}`;
const api = `https://api.eventhub.example.test:${port}`;
const browser = await chromium.launch({
  args: ["--no-proxy-server", "--host-resolver-rules=MAP *.example.test 127.0.0.1"],
});
try {
  const context = await browser.newContext({ ignoreHTTPSErrors: true, storageState: state });
  const session = (await context.cookies(api)).find((cookie) => cookie.name === "eventhub_session");
  assert.ok(session);
  assert.equal((await fetch(`${observer}/_observer/records`, { method: "DELETE" })).status, 200);
  const page = await context.newPage();
  const response = await page.goto(`${web}/en/technical`);
  assert.ok(response && response.status() === 200);
  await page.getByText("CSRF context is available.", { exact: true }).waitFor();
  assert.ok(!response.headers()["set-cookie"]);
  assert.ok(!(await response.text()).includes(session.value));
  const records = await (await fetch(`${observer}/_observer/records`)).json();
  assert.equal(records.length, 1);
  assert.equal(
    records[0].session,
    createHash("sha256").update(`${session.name}=${session.value}`).digest("hex"),
  );
  assert.deepEqual(records[0].cookieNames, ["eventhub_session"]);
  assert.equal(records[0].status, 200);
  assert.ok(records[0].instance);
  const value = await page.evaluate(async (api) => {
    const response = await fetch(`${api}/_test/session`, { credentials: "include" });
    return response.json();
  }, api);
  assert.deepEqual(value, { value: 1 });
  console.log("SSR retained the same browser session after stopping one API instance.");
  await context.close();
} finally {
  await browser.close();
}
