import { describe, expect, it } from "vitest";

import { createBrowserClient, createServerClient } from "../../src/index";

const baseURL = "https://api.example.test";
const requestId = "req-123";
function response(body: unknown = { status: "ready" }, status = 200, headers: HeadersInit = {}) {
  return new Response(body === undefined ? null : JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json", "X-Request-ID": requestId, ...headers },
  });
}
const problem = {
  type: "about:blank",
  title: "Unavailable",
  status: 503,
  code: "NOT_READY",
  requestId,
  errors: { field: ["Invalid"] },
};

describe("validated generated operations", () => {
  it("returns validated readiness through the generated operation", async () => {
    const api = createBrowserClient({ baseURL, fetch: async () => response() });
    await expect(api.getReadiness()).resolves.toEqual({ status: "ready" });
  });

  it("rejects an invalid success and keeps only a safe request ID", async () => {
    const api = createBrowserClient({
      baseURL,
      fetch: async () => response({ status: "secret-invalid" }),
    });
    const error = await api.getReadiness().catch((error: unknown) => error);
    expect(error).toMatchObject({ kind: "schema", requestId });
    expect(JSON.stringify(error)).not.toContain("secret-invalid");
    expect(String(error)).not.toContain("secret-invalid");
  });

  it.each([
    ["bad JSON", "{secret-invalid", "application/json"],
    ["wrong media type", '{"status":"ready"}', "text/plain"],
    ["missing media type", '{"status":"ready"}', ""],
  ])("rejects %s", async (_name, body, contentType) => {
    const api = createBrowserClient({
      baseURL,
      fetch: async () =>
        new Response(body, { headers: { "Content-Type": contentType, "X-Request-ID": requestId } }),
    });
    await expect(api.getReadiness()).rejects.toMatchObject({ kind: "schema", requestId });
  });

  it("accepts the specified empty liveness response", async () => {
    const api = createBrowserClient({
      baseURL,
      fetch: async () =>
        new Response(null, { status: 204, headers: { "X-Request-ID": requestId } }),
    });
    await expect(api.getLiveness()).resolves.toBeUndefined();
  });

  it("rejects an unexpected success status", async () => {
    const api = createBrowserClient({
      baseURL,
      fetch: async () =>
        new Response(null, { status: 204, headers: { "X-Request-ID": requestId } }),
    });
    await expect(api.getReadiness()).rejects.toMatchObject({ kind: "schema" });
  });

  it("rejects missing required correlation headers", async () => {
    const api = createBrowserClient({
      baseURL,
      fetch: async () =>
        new Response('{"status":"ready"}', { headers: { "Content-Type": "application/json" } }),
    });
    await expect(api.getReadiness()).rejects.toMatchObject({ kind: "schema" });
  });

  it("preserves problem fields without raw extensions or detail in the error", async () => {
    const api = createBrowserClient({
      baseURL,
      fetch: async () =>
        response({ ...problem, detail: "secret-detail", debug: "secret-debug" }, 503, {
          "Content-Type": "application/problem+json",
        }),
    });
    const error = await api.getReadiness().catch((error: unknown) => error);
    expect(error).toMatchObject({
      kind: "problem",
      status: 503,
      requestId,
      problem: { code: "NOT_READY", errors: { field: ["Invalid"] } },
    });
    expect(JSON.stringify(error)).not.toContain("secret-");
    expect(String(error)).not.toContain("Unavailable");
  });

  it.each([
    ["wrong problem status", { ...problem, status: 500 }, "application/problem+json"],
    ["wrong problem shape", { status: 503 }, "application/problem+json"],
    ["wrong problem content type", problem, "application/json"],
    [
      "mismatched problem request ID",
      { ...problem, requestId: "other" },
      "application/problem+json",
    ],
  ])("rejects %s", async (_name, body, contentType) => {
    const api = createBrowserClient({
      baseURL,
      fetch: async () => response(body, 503, { "Content-Type": contentType }),
    });
    await expect(api.getReadiness()).rejects.toMatchObject({ kind: "schema", requestId });
  });

  it("keeps network errors safe", async () => {
    const api = createBrowserClient({
      baseURL,
      fetch: async () => {
        throw new Error("secret-cookie");
      },
    });
    const error = await api.getReadiness().catch((error: unknown) => error);
    expect(error).toMatchObject({ kind: "network" });
    expect(JSON.stringify(error) + String(error)).not.toContain("secret-cookie");
  });

  it("passes AbortSignal and reports cancellation distinctly", async () => {
    const controller = new AbortController();
    const api = createBrowserClient({
      baseURL,
      fetch: async (request: Request) => {
        expect(request.signal.aborted).toBe(true);
        throw new DOMException("secret-reason", "AbortError");
      },
    });
    controller.abort();
    await expect(api.getReadiness({ signal: controller.signal })).rejects.toMatchObject({
      kind: "abort",
    });
  });

  it("sends browser credentials, CSRF, headers and no-store explicitly", async () => {
    const requests: Request[] = [];
    const api = createBrowserClient({
      baseURL,
      headers: { "X-App": "web" },
      fetch: async (request: Request) => {
        requests.push(request);
        return response({ token: "session-token" }, 200, { "Cache-Control": "no-store" });
      },
    });
    await expect(
      api.getCsrfContext({ csrfToken: "old-token", headers: { "X-Trace": "trace" } }),
    ).resolves.toEqual({ token: "session-token" });
    expect(requests[0].url).toBe("https://api.example.test/api/csrf");
    expect(requests[0].credentials).toBe("include");
    expect(requests[0].cache).toBe("no-store");
    expect(requests[0].headers.get("X-CSRF-Token")).toBe("old-token");
    expect(requests[0].headers.get("X-App")).toBe("web");
    expect(requests[0].headers.get("X-Trace")).toBe("trace");
  });

  it("rejects CSRF responses missing no-store", async () => {
    const api = createBrowserClient({ baseURL, fetch: async () => response({ token: "token" }) });
    await expect(api.getCsrfContext()).rejects.toMatchObject({ kind: "schema" });
  });

  it.each([
    "max-age=0, must-revalidate, no-store, private",
    "private, no-store",
    "No-Store, must-revalidate",
  ])("accepts a CSRF response with a no-store directive: %s", async (cacheControl) => {
    const api = createBrowserClient({
      baseURL,
      fetch: async () => response({ token: "token" }, 200, { "Cache-Control": cacheControl }),
    });
    await expect(api.getCsrfContext()).resolves.toEqual({ token: "token" });
  });

  it.each([
    "private, max-age=0",
    "private, no-store-please",
    "no-store=1",
    'private="token,no-store,other"',
    "no-store, public",
    "no-store, must-understand",
    "no-store, max-age=60",
  ])("rejects a CSRF response without a real no-store directive: %s", async (cacheControl) => {
    const api = createBrowserClient({
      baseURL,
      fetch: async () => response({ token: "token" }, 200, { "Cache-Control": cacheControl }),
    });
    await expect(api.getCsrfContext()).rejects.toMatchObject({ kind: "schema" });
  });

  it("isolates concurrent server sessions and filters unrelated cookies", async () => {
    const seen: string[] = [];
    const fetch = async (request: Request) => {
      await Promise.resolve();
      seen.push(request.headers.get("cookie") ?? "");
      expect(request.credentials).toBe("omit");
      expect(request.redirect).toBe("error");
      return response();
    };
    const a = createServerClient({
      baseURL,
      cookieHeader: "analytics=secret; eventhub_session=A",
      fetch,
    });
    const b = createServerClient({
      baseURL,
      cookieHeader: "eventhub_session=B; cms=secret",
      fetch,
    });
    await Promise.all([a.getReadiness(), b.getReadiness(), a.getReadiness()]);
    expect(seen.sort()).toEqual(["eventhub_session=A", "eventhub_session=A", "eventhub_session=B"]);
  });

  it("rejects redirects before they can forward server cookies", async () => {
    let calls = 0;
    const api = createServerClient({
      baseURL,
      cookieHeader: "eventhub_session=A",
      fetch: async (request: Request) => {
        calls++;
        expect(request.redirect).toBe("error");
        return new Response(null, { status: 302, headers: { Location: "https://evil.test" } });
      },
    });
    await expect(api.getReadiness()).rejects.toMatchObject({ kind: "schema" });
    expect(calls).toBe(1);
  });

  it("rejects cookie smuggling through configured headers", () => {
    expect(() => createServerClient({ baseURL, headers: { Cookie: "other=secret" } })).toThrow();
    expect(() => createBrowserClient({ baseURL, headers: { Cookie: "other=secret" } })).toThrow();
  });

  it("rejects duplicate allowed cookies and unsafe API URLs", () => {
    expect(() =>
      createServerClient({ baseURL, cookieHeader: "eventhub_session=A; eventhub_session=B" }),
    ).toThrow();
    for (const url of [
      "https://user:password@api.example.test",
      "https://api.example.test/path",
      "file:///tmp/api",
    ]) {
      expect(() => createServerClient({ baseURL: url })).toThrow();
    }
  });
});
