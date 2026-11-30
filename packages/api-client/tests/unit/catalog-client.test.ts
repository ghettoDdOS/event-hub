import { expect, it, vi } from "vitest";

import { ApiClientError, createBrowserClient, createServerClient } from "../../src/index";

const baseURL = "https://api.example.test";
const eventId = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";
const emptyPage = { items: [], nextCursor: null };

function response(body: unknown, headers?: Record<string, string>) {
  return Response.json(body, {
    headers: { "X-Request-ID": "catalog-test", "Cache-Control": "no-store", ...headers },
  });
}

it("reads the catalog anonymously even from a session-scoped client", async () => {
  const fetch = vi.fn(async (_request: Request) => response(emptyPage));
  const api = createServerClient({
    baseURL,
    cookieHeader: "eventhub_session=allowed; unrelated=private",
    headers: { Authorization: "private", "X-CSRF-Token": "private" },
    fetch,
  });
  await expect(api.listCatalogEvents({ locale: "ru", q: "ИИ" })).resolves.toEqual(emptyPage);
  const request = fetch.mock.calls[0]![0];
  expect(fetch).toHaveBeenCalledTimes(1);
  expect(request.method).toBe("GET");
  expect(request.credentials).toBe("omit");
  expect(request.cache).toBe("no-store");
  expect(request.redirect).toBe("error");
  expect(request.headers.has("Cookie")).toBe(false);
  expect(request.headers.has("Authorization")).toBe(false);
  expect(request.headers.has("X-CSRF-Token")).toBe(false);
  expect(new URL(request.url).searchParams.get("q")).toBe("ИИ");
});

it.each([undefined, "other=private; eventhub_session=allowed"])(
  "only forwards the allowlisted session on the detail request (%s)",
  async (cookieHeader) => {
    const stub = { visibility: "withdrawn", eventId };
    const fetch = vi.fn(async (_request: Request) => response(stub, { "X-Robots-Tag": "noindex" }));
    const api = createServerClient({ baseURL, cookieHeader, fetch });
    await expect(api.getCatalogEvent(eventId, { locale: "en" })).resolves.toEqual({
      event: stub,
      noindex: true,
    });
    expect(fetch).toHaveBeenCalledTimes(1);
    const request = fetch.mock.calls[0]![0];
    expect(request.headers.get("Cookie")).toBe(cookieHeader ? "eventhub_session=allowed" : null);
    expect(request.headers.has("X-CSRF-Token")).toBe(false);
  },
);

it("rejects an unexpected Set-Cookie on a read without exposing it", async () => {
  const api = createServerClient({
    baseURL,
    fetch: async () => response(emptyPage, { "Set-Cookie": "eventhub_session=private" }),
  });
  const error = await api.listCatalogEvents({ locale: "en" }).catch((cause: unknown) => cause);
  expect(error).toBeInstanceOf(ApiClientError);
  expect(error).toMatchObject({ kind: "schema" });
  expect(JSON.stringify(error)).not.toContain("private");
});

it("discards the upstream session refresh on a scoped detail read but rejects it for a guest", async () => {
  const stub = { visibility: "withdrawn", eventId };
  const fetch = async () =>
    response(stub, {
      "X-Robots-Tag": "noindex",
      "Set-Cookie": "eventhub_session=refreshed-session; Secure; HttpOnly",
    });
  const scoped = createServerClient({ baseURL, cookieHeader: "eventhub_session=allowed", fetch });
  await expect(scoped.getCatalogEvent(eventId, { locale: "en" })).resolves.toEqual({
    event: stub,
    noindex: true,
  });
  const guest = createServerClient({ baseURL, fetch });
  await expect(guest.getCatalogEvent(eventId, { locale: "en" })).rejects.toMatchObject({
    kind: "schema",
  });
});

it("rejects a withdrawn representation containing unexpected private data", async () => {
  const api = createServerClient({
    baseURL,
    fetch: async () =>
      response(
        { visibility: "withdrawn", eventId, title: "private" },
        { "X-Robots-Tag": "noindex" },
      ),
  });
  const error = await api
    .getCatalogEvent(eventId, { locale: "en" })
    .catch((cause: unknown) => cause);
  expect(error).toBeInstanceOf(ApiClientError);
  expect(JSON.stringify(error)).not.toContain("private");
});

it("rejects an invalid page as a safe schema error", async () => {
  const api = createServerClient({
    baseURL,
    fetch: async () => response({ items: ["private"], nextCursor: null }),
  });
  const error = await api.listCatalogEvents({ locale: "en" }).catch((cause: unknown) => cause);
  expect(error).toBeInstanceOf(ApiClientError);
  expect(error).toMatchObject({ kind: "schema", status: 200, requestId: "catalog-test" });
  expect(JSON.stringify(error)).not.toContain("private");
});

it("reads availability directly with browser credentials and propagates cancellation", async () => {
  const controller = new AbortController();
  const fetch = vi.fn(async (request: Request) => {
    controller.abort();
    expect(request.signal.aborted).toBe(true);
    throw new DOMException("aborted", "AbortError");
  });
  const api = createBrowserClient({ baseURL, fetch });
  await expect(
    api.getCatalogEventAvailability(eventId, { signal: controller.signal }),
  ).rejects.toMatchObject({ kind: "abort" });
  const request = fetch.mock.calls[0]![0];
  expect(request.method).toBe("GET");
  expect(request.credentials).toBe("include");
  expect(request.url).toBe(`${baseURL}/api/events/${eventId}/availability`);
});
