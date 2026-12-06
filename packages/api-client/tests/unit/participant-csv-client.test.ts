import { createBrowserClient, createServerClient } from "@eventhub/api-client";
import { expect, it } from "vitest";

const baseURL = "https://api.example.test";
const eventId = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";
const exportId = "8053e469-af29-48bf-9e92-9cd22e805a62";
const options = { csrfToken: "fixture-csrf", idempotencyKey: "csv.intent~1" };
const preparing = {
  eventId,
  exportId,
  status: "preparing",
  filterStatus: null,
  createdAt: "2026-12-04T10:00:00Z",
  readyAt: null,
  expiresAt: null,
  downloadAvailable: false,
  failureCode: null,
};
const headers = {
  "X-Request-ID": "csv-fixture",
  "Cache-Control": "no-store",
  "X-Robots-Tag": "noindex",
};
function json(body: unknown, status = 200, extra: HeadersInit = {}) {
  return Response.json(body, { status, headers: { ...headers, ...extra } });
}
function problem(status: number) {
  return json(
    {
      type: "about:blank",
      title: "Rejected",
      detail: "private data",
      status,
      code: `CSV_${status}`,
      requestId: "csv-fixture",
    },
    status,
    { "Content-Type": "application/problem+json" },
  );
}

it("captures only the status and replays the same command with browser security guarantees", async () => {
  const requests: Request[] = [];
  const api = createBrowserClient({
    baseURL,
    fetch: async (request) => {
      requests.push(request);
      if (requests.length === 1) throw new Error("unknown outcome");
      return json(preparing, 202, { "X-Robots-Tag": "" });
    },
  });
  expect(api.createParticipantCsvExport).toBeTypeOf("function");
  await expect(
    api.createParticipantCsvExport(eventId, { status: null }, options),
  ).rejects.toMatchObject({ kind: "network" });
  await expect(api.createParticipantCsvExport(eventId, { status: null }, options)).resolves.toEqual(
    preparing,
  );
  expect(requests).toHaveLength(2);
  for (const request of requests) {
    expect(request.url).toBe(`${baseURL}/api/events/${eventId}/participants/exports`);
    expect(request.method).toBe("POST");
    expect(request.credentials).toBe("include");
    expect(request.cache).toBe("no-store");
    expect(request.redirect).toBe("error");
    expect(request.headers.get("X-CSRF-Token")).toBe("fixture-csrf");
    expect(request.headers.get("Idempotency-Key")).toBe("csv.intent~1");
    expect(await request.json()).toEqual({ status: null });
  }
});

it("validates CSV command input before sending", async () => {
  let calls = 0;
  const api = createBrowserClient({
    baseURL,
    fetch: async () => {
      calls++;
      return json(preparing, 202);
    },
  });
  expect(api.createParticipantCsvExport).toBeTypeOf("function");
  for (const input of [{ status: "unknown" }, { status: null, cursor: "page-2" }, {}]) {
    // @ts-expect-error Deliberately invalid runtime input.
    await expect(api.createParticipantCsvExport(eventId, input, options)).rejects.toMatchObject({
      kind: "schema",
    });
  }
  await expect(
    api.createParticipantCsvExport("invalid", { status: null }, options),
  ).rejects.toMatchObject({ kind: "schema" });
  await expect(
    api.createParticipantCsvExport(eventId, { status: null }, { ...options, idempotencyKey: "" }),
  ).rejects.toMatchObject({ kind: "schema" });
  expect(calls).toBe(0);
});

it("reads state using only the allowed server session and validates resource identity", async () => {
  const requests: Request[] = [];
  const api = createServerClient({
    baseURL,
    cookieHeader: "unrelated=secret; eventhub_session=owner",
    fetch: async (request) => {
      requests.push(request);
      return json(preparing);
    },
  });
  expect(api.getParticipantCsvExport).toBeTypeOf("function");
  await expect(api.getParticipantCsvExport(eventId, exportId)).resolves.toEqual(preparing);
  expect(requests[0]!.url).toBe(
    `${baseURL}/api/events/${eventId}/participants/exports/${exportId}`,
  );
  expect(requests[0]!.headers.get("Cookie")).toBe("eventhub_session=owner");
  expect(requests[0]!.credentials).toBe("omit");
});

const ready = {
  ...preparing,
  status: "ready",
  readyAt: "2026-12-04T10:00:01Z",
  expiresAt: "2026-12-05T10:00:01Z",
  downloadAvailable: true,
};

it("accepts ready export timestamps in the same UTC wire format as creation", async () => {
  const api = createBrowserClient({ baseURL, fetch: async () => json(ready) });
  await expect(api.getParticipantCsvExport(eventId, exportId)).resolves.toEqual(ready);
});

it.each(["createdAt", "readyAt", "expiresAt"] as const)(
  "rejects a CSV state with an offset instead of the contracted UTC Z in %s",
  async (field) => {
    const api = createBrowserClient({
      baseURL,
      fetch: async () => json({ ...ready, [field]: "2026-12-04T10:00:00+00:00" }),
    });
    await expect(api.getParticipantCsvExport(eventId, exportId)).rejects.toMatchObject({
      kind: "schema",
    });
  },
);

it.each([
  { ...preparing, eventId: exportId },
  { ...preparing, exportId: eventId },
])("rejects state from another resource: %j", async (body) => {
  const api = createBrowserClient({ baseURL, fetch: async () => json(body) });
  expect(api.getParticipantCsvExport).toBeTypeOf("function");
  await expect(api.getParticipantCsvExport(eventId, exportId)).rejects.toMatchObject({
    kind: "schema",
  });
});

it("downloads untouched binary bytes through the current session without redirects or caching", async () => {
  const bytes = new Uint8Array([0xef, 0xbb, 0xbf, 0x61, 0x2c, 0x22, 0x62, 0x22, 0x0d, 0x0a]);
  const requests: Request[] = [];
  const api = createBrowserClient({
    baseURL,
    fetch: async (request) => {
      requests.push(request);
      return new Response(bytes, {
        headers: { ...headers, "Content-Type": "text/csv; charset=utf-8" },
      });
    },
  });
  expect(api.downloadParticipantCsvExport).toBeTypeOf("function");
  const blob = await api.downloadParticipantCsvExport(eventId, exportId);
  expect(blob).toBeInstanceOf(Blob);
  expect(new Uint8Array(await blob.arrayBuffer())).toEqual(bytes);
  expect(requests).toHaveLength(1);
  expect(requests[0]!.url).toBe(
    `${baseURL}/api/events/${eventId}/participants/exports/${exportId}/download`,
  );
  expect(requests[0]!.credentials).toBe("include");
  expect(requests[0]!.cache).toBe("no-store");
  expect(requests[0]!.redirect).toBe("error");
});

it.each(["no-store, private", "private, no-store", "No-Store, must-revalidate"])(
  "accepts a private download with safe no-store companions: %s",
  async (cacheControl) => {
    const api = createServerClient({
      baseURL,
      fetch: async () =>
        new Response(new Uint8Array([0xef, 0xbb, 0xbf, 65]), {
          headers: { ...headers, "Content-Type": "text/csv", "Cache-Control": cacheControl },
        }),
    });
    const blob = await api.downloadParticipantCsvExport(eventId, exportId);
    expect(new Uint8Array(await blob.arrayBuffer())).toEqual(
      new Uint8Array([0xef, 0xbb, 0xbf, 65]),
    );
  },
);

it.each([401, 403, 404, 409, 410, 503])(
  "keeps download failure %s as a safe Problem, never a blob",
  async (status) => {
    const api = createBrowserClient({ baseURL, fetch: async () => problem(status) });
    expect(api.downloadParticipantCsvExport).toBeTypeOf("function");
    const error = await api
      .downloadParticipantCsvExport(eventId, exportId)
      .catch((error: unknown) => error);
    expect(error).toMatchObject({ kind: "problem", status, problem: { code: `CSV_${status}` } });
    expect(JSON.stringify(error)).not.toContain("private");
  },
);

it.each([
  [201, "text/csv", "no-store", "noindex"],
  [200, "text/html", "no-store", "noindex"],
  [200, "application/json", "no-store", "noindex"],
  [200, "text/csv", "public", "noindex"],
  [200, "text/csv", "no-store", ""],
])("rejects invalid server download metadata %s/%s/%s/%s", async (status, type, cache, robots) => {
  const api = createServerClient({
    baseURL,
    fetch: async () =>
      new Response("private body", {
        status,
        headers: {
          ...headers,
          "Content-Type": type,
          "Cache-Control": cache,
          "X-Robots-Tag": robots,
        },
      }),
  });
  expect(api.downloadParticipantCsvExport).toBeTypeOf("function");
  await expect(api.downloadParticipantCsvExport(eventId, exportId)).rejects.toMatchObject({
    kind: "schema",
  });
});

it("cancels the binary body read without leaking its underlying error", async () => {
  const controller = new AbortController();
  const api = createBrowserClient({
    baseURL,
    fetch: async () => {
      controller.abort();
      return new Response(
        new ReadableStream({
          start(stream) {
            stream.error(new Error("private body diagnostic"));
          },
        }),
        { headers: { ...headers, "Content-Type": "text/csv" } },
      );
    },
  });
  expect(api.downloadParticipantCsvExport).toBeTypeOf("function");
  const error = await api
    .downloadParticipantCsvExport(eventId, exportId, { signal: controller.signal })
    .catch((error: unknown) => error);
  expect(error).toMatchObject({ kind: "abort" });
  expect(JSON.stringify(error)).not.toContain("private");
});
