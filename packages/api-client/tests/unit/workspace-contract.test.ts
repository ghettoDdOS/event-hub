import { createBrowserClient, createServerClient } from "@eventhub/api-client";
import * as schemas from "@eventhub/api-client/schemas";
import { expect, it } from "vitest";

const id = "8053e469-af29-48bf-9e92-9cd22e805a62";
const at = "2026-11-24T18:00:00Z";
const personal = { orderId: id, eventId: id, status: "cancelled", createdAt: at };
const privateHeaders = {
  "Cache-Control": "no-store",
  "X-Robots-Tag": "noindex",
  "X-Request-ID": "workspace-test",
};

it("bounds all workspace pages and keeps the organizational status filter explicit", () => {
  for (const query of [
    schemas.listOwnOrdersQuerySchema,
    schemas.listOwnRegistrationsQuerySchema,
    schemas.listEventParticipantsQuerySchema,
  ]) {
    expect(query).toBeDefined();
    expect(query.safeParse({ cursor: "next.page", pageSize: 100 }).success).toBe(true);
    expect(query.safeParse({ pageSize: 101 }).success).toBe(false);
    expect(query.safeParse({ cursor: "a".repeat(2049) }).success).toBe(false);
  }
  expect(schemas.listEventParticipantsQuerySchema.safeParse({ status: "expired" }).success).toBe(
    true,
  );
  expect(schemas.listEventParticipantsQuerySchema.safeParse({ status: "succeeded" }).success).toBe(
    false,
  );
});

it("keeps refund processing separate from released registrations and limits personal fields", () => {
  const owned = {
    ...personal,
    price: { unitPriceMinor: 19900, totalMinor: 19900, currency: "RUB" },
    paymentStatus: "succeeded",
    refundProcessing: true,
  };
  const attendee = {
    ...personal,
    registrationId: id,
    eventStartsAt: at,
    allowedActions: [],
    refundStatus: "processing",
  };
  expect(schemas.listOwnOrdersStatus200Schema.parse({ items: [owned], nextCursor: null })).toEqual({
    items: [owned],
    nextCursor: null,
  });
  expect(
    schemas.listOwnRegistrationsStatus200Schema.safeParse({
      items: [{ ...attendee, redirectUrl: "https://gateway.example.test/pay/other" }],
      nextCursor: null,
    }).success,
  ).toBe(false);
  expect(
    schemas.listOwnRegistrationsStatus200Schema.parse({ items: [attendee], nextCursor: null }),
  ).toEqual({ items: [attendee], nextCursor: null });
});

it("reads personal orders and registrations only through their respective private projections", async () => {
  const paths: string[] = [];
  let includeOtherAttendee = false;
  const api = createServerClient({
    baseURL: "https://api.example.test",
    cookieHeader: "eventhub_session=workspace-personal",
    fetch: async (request) => {
      const { pathname, searchParams } = new URL(request.url);
      paths.push(pathname);
      expect(request.headers.get("Cookie")).toBe("eventhub_session=workspace-personal");
      expect(request.cache).toBe("no-store");
      if (pathname === "/api/me/orders") {
        expect(searchParams.get("cursor")).toBe("ordered-next");
        return Response.json(
          {
            items: [
              {
                ...personal,
                price: { unitPriceMinor: 19900, totalMinor: 19900, currency: "RUB" },
                paymentStatus: "succeeded",
                refundProcessing: true,
              },
            ],
            nextCursor: null,
          },
          { headers: privateHeaders },
        );
      }
      return Response.json(
        {
          items: includeOtherAttendee
            ? [
                {
                  ...personal,
                  registrationId: id,
                  eventStartsAt: at,
                  allowedActions: [],
                  refundStatus: "processing",
                  payer: "must-not-expose",
                },
              ]
            : [],
          nextCursor: null,
        },
        { headers: privateHeaders },
      );
    },
  });
  expect((await api.listOwnOrders({ cursor: "ordered-next" })).items).toHaveLength(1);
  expect(await api.listOwnRegistrations({})).toEqual({ items: [], nextCursor: null });
  includeOtherAttendee = true;
  await expect(api.listOwnRegistrations({})).rejects.toMatchObject({ kind: "schema" });
  expect(paths).toEqual(["/api/me/orders", "/api/me/registrations", "/api/me/registrations"]);
});

it("requires the venue zone field only for opted-in registration reads", async () => {
  const attendee = {
    ...personal,
    registrationId: id,
    eventStartsAt: at,
    allowedActions: [],
    refundStatus: "none",
  };
  let eventTimeZone: string | null | undefined;
  const queryValues: (string | null)[] = [];
  const api = createServerClient({
    baseURL: "https://api.example.test",
    cookieHeader: "eventhub_session=workspace-personal",
    fetch: async (request) => {
      queryValues.push(new URL(request.url).searchParams.get("includeVenueTimeZone"));
      return Response.json(
        { items: [{ ...attendee, eventTimeZone }], nextCursor: null },
        {
          headers: privateHeaders,
        },
      );
    },
  });
  expect((await api.listOwnRegistrations({})).items).toEqual([attendee]);
  await expect(api.listOwnRegistrations({ includeVenueTimeZone: true })).rejects.toMatchObject({
    kind: "schema",
  });
  eventTimeZone = "Europe/Moscow";
  await expect(api.listOwnRegistrations({})).rejects.toMatchObject({ kind: "schema" });
  expect(
    (await api.listOwnRegistrations({ includeVenueTimeZone: true })).items[0]?.eventTimeZone,
  ).toBe("Europe/Moscow");
  eventTimeZone = null;
  expect(
    (await api.listOwnRegistrations({ includeVenueTimeZone: true })).items[0]?.eventTimeZone,
  ).toBeNull();
  expect(queryValues).toEqual([null, "true", null, "true", "true"]);
});

it("provides a capacity warning and an accepted safe retry without financial controls", () => {
  const list = {
    eventId: id,
    capacity: 10,
    occupied: 12,
    overCapacity: true,
    items: [
      { registrationId: id, name: "Pat", email: "pat@example.test", createdAt: at, status: "held" },
    ],
    nextCursor: null,
  };
  expect(schemas.listEventParticipantsStatus200Schema.parse(list)).toEqual(list);
  const retry = { operationId: id, retryId: id, status: "accepted" };
  expect(schemas.retryOriginalOperationStatus202Schema.parse(retry)).toEqual(retry);
  expect(
    schemas.retryOriginalOperationStatus202Schema.safeParse({ ...retry, status: "paid" }).success,
  ).toBe(false);
});

it("reads the private financial history through validated session transport", async () => {
  const operation = {
    operationId: id,
    kind: "payment.refund",
    stage: "started",
    code: "external_outcome_unknown",
    history: [
      {
        mode: "original",
        stage: "failure_reported",
        code: "external_outcome_unknown",
        queuedAt: at,
        updatedAt: at,
      },
    ],
    historyTruncated: false,
  };
  let variant: unknown = operation;
  const api = createServerClient({
    baseURL: "https://api.example.test",
    cookieHeader: "other=fixture; eventhub_session=admin-session",
    fetch: async (request) => {
      expect(request.url).toBe(`https://api.example.test/api/admin/operations/${id}`);
      expect(request.method).toBe("GET");
      expect(request.headers.get("Cookie")).toBe("eventhub_session=admin-session");
      expect(request.cache).toBe("no-store");
      return Response.json(variant, {
        headers: {
          "Cache-Control": "no-store",
          "X-Robots-Tag": "noindex",
          "X-Request-ID": "operation-history-test",
        },
      });
    },
  });
  await expect(api.getOperationDiagnostics(id)).resolves.toEqual(operation);
  for (const invalid of [
    { ...operation, providerKey: "private" },
    { ...operation, code: "unknown-provider-payload" },
    { ...operation, history: Array(21).fill(operation.history[0]) },
    { ...operation, operationId: "ba9f6036-5924-4f52-ab65-a56ed220fb7f" },
  ]) {
    variant = invalid;
    await expect(api.getOperationDiagnostics(id)).rejects.toMatchObject({ kind: "schema" });
  }
});

it("loads private workspace pages and rejects pages without noindex", async () => {
  const page = {
    items: [{ eventId: id, title: "Hidden workshop", startsAt: at, status: "hidden" }],
    nextCursor: "workspace.next",
  };
  let noindex = true;
  const api = createServerClient({
    baseURL: "https://api.example.test",
    cookieHeader: "tracking=ignored; eventhub_session=organizer-session",
    fetch: async (request) => {
      const url = new URL(request.url);
      expect(url.pathname).toBe("/api/workspace/events");
      expect(Object.fromEntries(url.searchParams)).toEqual({
        locale: "en",
        pageSize: "2",
        cursor: "workspace.previous",
      });
      expect(request.headers.get("Cookie")).toBe("eventhub_session=organizer-session");
      expect(request.cache).toBe("no-store");
      expect(request.redirect).toBe("error");
      return Response.json(page, {
        headers: noindex ? privateHeaders : { ...privateHeaders, "X-Robots-Tag": "index" },
      });
    },
  });
  const query = { locale: "en", pageSize: 2, cursor: "workspace.previous" } as const;
  await expect(api.listWorkspaceEvents(query)).resolves.toEqual(page);
  noindex = false;
  await expect(api.listWorkspaceEvents(query)).rejects.toMatchObject({ kind: "schema" });
});

it("preserves participant filters and treats unavailable authorization as a failure", async () => {
  const page = {
    eventId: id,
    capacity: 1,
    occupied: 2,
    overCapacity: true,
    items: [],
    nextCursor: null,
  };
  let status = 200;
  let eventId = id;
  const api = createServerClient({
    baseURL: "https://api.example.test",
    fetch: async (request) => {
      const url = new URL(request.url);
      expect(url.pathname).toBe(`/api/events/${id}/participants`);
      expect(url.searchParams.get("status")).toBe("held");
      expect(url.searchParams.get("cursor")).toBe("event.next");
      return status === 200
        ? Response.json({ ...page, eventId }, { headers: privateHeaders })
        : Response.json(
            {
              type: "about:blank",
              title: "Unavailable",
              status,
              requestId: "workspace-test",
              code: "CMS_ASSIGNMENT_UNAVAILABLE",
            },
            { status, headers: { ...privateHeaders, "Content-Type": "application/problem+json" } },
          );
    },
  });
  const read = () => api.listEventParticipants(id, { status: "held", cursor: "event.next" });
  await expect(read()).resolves.toEqual(page);
  eventId = "ba9f6036-5924-4f52-ab65-a56ed220fb7f";
  await expect(read()).rejects.toMatchObject({ kind: "schema" });
  status = 503;
  await expect(read()).rejects.toMatchObject({
    kind: "problem",
    status: 503,
    problem: { code: "CMS_ASSIGNMENT_UNAVAILABLE" },
  });
});

it("sends a deliberate browser retry without replacement inputs and only accepts 202", async () => {
  const accepted = { operationId: id, retryId: id, status: "accepted" };
  let status = 202;
  let requests = 0;
  const api = createBrowserClient({
    baseURL: "https://api.example.test",
    fetch: async (request) => {
      ++requests;
      expect(request.url).toBe(`https://api.example.test/api/admin/operations/${id}/retry`);
      expect(request.method).toBe("POST");
      expect(request.credentials).toBe("include");
      expect(request.headers.get("X-CSRF-Token")).toBe("session-token");
      expect(request.headers.get("Idempotency-Key")).toBe("deliberate-retry");
      expect(request.body).toBeNull();
      return Response.json(accepted, {
        status,
        headers: { "Cache-Control": "no-store", "X-Request-ID": "workspace-test" },
      });
    },
  });
  const options = { csrfToken: "session-token", idempotencyKey: "deliberate-retry" };
  await expect(api.retryOriginalOperation(id, { ...options, csrfToken: "" })).rejects.toMatchObject(
    {
      kind: "schema",
    },
  );
  expect(requests).toBe(0);
  await expect(api.retryOriginalOperation(id, options)).resolves.toEqual(accepted);
  status = 200;
  await expect(api.retryOriginalOperation(id, options)).rejects.toMatchObject({ kind: "schema" });
  expect(requests).toBe(2);
});
