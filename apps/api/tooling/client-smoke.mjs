import assert from "node:assert/strict";
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";

const baseURL = process.env.API_SMOKE_ORIGIN;
const entry = process.env.API_CLIENT_ENTRY;
assert.ok(baseURL && entry, "Set API_SMOKE_ORIGIN and API_CLIENT_ENTRY");
const { createBrowserClient, createServerClient } = await import(
  pathToFileURL(resolve(entry)).href
);

const server = createServerClient({ baseURL });
assert.equal(await server.getLiveness(), undefined);
assert.deepEqual(await server.getReadiness(), { status: "ready" });

let sessionCookie;
let cacheControl;
let browserRequest;
let browserHeaders;
const browser = createBrowserClient({
  baseURL,
  fetch: async (request) => {
    browserRequest = request;
    request.headers.set("Origin", "https://eventhub.example.test");
    const response = await fetch(request);
    browserHeaders = response.headers;
    sessionCookie = response.headers.get("Set-Cookie")?.split(";", 1)[0];
    cacheControl = response.headers.get("Cache-Control");
    return response;
  },
});
const context = await browser.getCsrfContext({
  headers: { "X-Request-ID": "backend-client-smoke" },
});
assert.equal(browserRequest.credentials, "include");
assert.equal(browserRequest.cache, "no-store");
assert.equal(browserHeaders.get("Access-Control-Allow-Origin"), "https://eventhub.example.test");
assert.equal(browserHeaders.get("Access-Control-Allow-Credentials"), "true");
assert.equal(browserHeaders.get("X-Request-ID"), "backend-client-smoke");
assert.equal(typeof context.token, "string");
assert.ok(context.token.length > 0);
assert.ok(sessionCookie?.startsWith("eventhub_session="));

let ssrRequest;
let renewedCookie;
const ssr = createServerClient({
  baseURL,
  cookieHeader: `unrelated=discard; ${sessionCookie}`,
  fetch: async (request) => {
    ssrRequest = request;
    const response = await fetch(request);
    renewedCookie = response.headers.has("Set-Cookie");
    return response;
  },
});
assert.equal(typeof (await ssr.getCsrfContext()).token, "string");
assert.equal(ssrRequest.credentials, "omit");
assert.equal(ssrRequest.headers.get("Cookie"), sessionCookie);
assert.equal(renewedCookie, false);
console.log(
  "Real generated-client smoke passed: liveness, readiness, browser CSRF, SSR cookie reuse.",
);
console.log(`Symfony Cache-Control accepted by generated schema: ${cacheControl}`);
