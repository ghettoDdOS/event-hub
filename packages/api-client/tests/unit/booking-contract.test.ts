import { createBrowserClient, createServerClient } from "@eventhub/api-client";
import * as schemas from "@eventhub/api-client/schemas";
import { expect, it } from "vitest";

const baseURL = "https://api.example.test";
const orderId = "8053e469-af29-48bf-9e92-9cd22e805a62";
const eventId = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";
const registrationId = "c7d09f31-9c3b-455e-a6a3-7f67ee7e5f75";
const requestId = "booking-req";
const participant = { name: "First", email: "First@example.test" };
const input = {
  eventId,
  confirmedPriceMinor: 0,
  locale: "ru" as const,
  participants: [
    participant,
    { name: "Second", email: "second@example.test" },
    { name: "Third", email: "third@example.test", locale: "en" as const },
  ],
};
const commandOptions = { csrfToken: "csrf-token", idempotencyKey: "Booking.intent~1" };
const at = "2026-11-24T18:00:00Z";
const held = { status: "held", holdExpiresAt: "2026-11-24T18:15:00Z" };
const confirmed = { status: "confirmed" };
const freePrice = { unitPriceMinor: 0, totalMinor: 0, currency: "RUB" };
const paidPrice = { unitPriceMinor: 25000, totalMinor: 75000, currency: "RUB" };
const accepted = { orderId, eventId, createdAt: at, serverNow: at };

function response(body: unknown, status: number, extraHeaders: HeadersInit = {}) {
  return new Response(JSON.stringify(body), {
    status,
    headers: {
      "X-Request-ID": requestId,
      "Cache-Control": "no-store",
      "X-Robots-Tag": "noindex",
      "Content-Type": status >= 400 ? "application/problem+json" : "application/json",
      ...extraHeaders,
    },
  });
}

function readOrder(state: typeof confirmed | typeof held, price: typeof freePrice) {
  return {
    ...accepted,
    state,
    price,
    eventStartsAt: "2026-11-25T18:00:00Z",
    allowedActions: ["cancelOrder"],
    participants: input.participants.map(({ name, email }, index) => ({
      registrationId: index === 0 ? registrationId : `${registrationId.slice(0, -1)}${index}`,
      name,
      email,
      allowedActions: state.status === "confirmed" ? ["cancelRegistration"] : [],
    })),
  };
}

it("accepts one or three colleagues and rejects invalid group shapes before sending", async () => {
  const schema = schemas.createBookingOrderBodySchema;
  expect(schema).toBeDefined();
  expect(schema.parse(input)).toEqual(input);
  expect(schema.safeParse({ ...input, participants: [participant] }).success).toBe(true);
  for (const invalid of [
    { ...input, participants: [] },
    { ...input, participants: [...input.participants, participant] },
    { ...input, participants: [{ ...participant, ownerId: orderId }] },
    { ...input, confirmedPriceMinor: 1.5 },
    { ...input, confirmedPriceMinor: -1 },
    { eventId, participants: input.participants },
  ]) {
    expect(schema.safeParse(invalid).success).toBe(false);
  }

  let calls = 0;
  const api = createBrowserClient({
    baseURL,
    fetch: async () => {
      calls++;
      return response({ ...accepted, state: confirmed, price: freePrice }, 201);
    },
  });
  for (const idempotencyKey of ["", "bad,key", "a".repeat(129), "key\n"]) {
    await expect(
      api.createBookingOrder(input, { ...commandOptions, idempotencyKey }),
    ).rejects.toMatchObject({
      kind: "schema",
    });
  }
  expect(calls).toBe(0);
});

it.each([
  { state: confirmed, price: freePrice },
  { state: held, price: paidPrice },
])(
  "uses the existing browser transport for a $state.status command and deliberate replay",
  async ({ state, price }) => {
    const calls: Request[] = [];
    const payload = { ...input, confirmedPriceMinor: price.unitPriceMinor };
    const result = { ...accepted, state, price };
    const api = createBrowserClient({
      baseURL,
      fetch: async (request) => {
        calls.push(request);
        if (calls.length === 1) throw new Error("unknown outcome");
        return response(result, 201, { "X-Robots-Tag": "" });
      },
    });

    expect(api.createBookingOrder).toBeTypeOf("function");
    await expect(api.createBookingOrder(payload, commandOptions)).rejects.toMatchObject({
      kind: "network",
    });
    expect(calls).toHaveLength(1);
    await expect(api.createBookingOrder(payload, commandOptions)).resolves.toEqual(result);
    expect(calls).toHaveLength(2);
    for (const request of calls) {
      expect(request.url).toBe(`${baseURL}/api/orders`);
      expect(request.method).toBe("POST");
      expect(request.credentials).toBe("include");
      expect(request.redirect).toBe("error");
      expect(request.cache).toBe("no-store");
      expect(request.headers.get("Idempotency-Key")).toBe("Booking.intent~1");
      expect(request.headers.get("X-CSRF-Token")).toBe("csrf-token");
      expect(await request.json()).toEqual(payload);
    }
  },
);

it.each([
  { state: confirmed, price: freePrice },
  { state: held, price: paidPrice },
])(
  "reads the $state.status order and its actions with only the owner session cookie",
  async ({ state, price }) => {
    const order = readOrder(state, price);
    const api = createServerClient({
      baseURL,
      cookieHeader: "unrelated=fixture; eventhub_session=owner-session",
      fetch: async (request) => {
        expect(request.method).toBe("GET");
        expect(request.url).toBe(`${baseURL}/api/orders/${orderId}`);
        expect(request.headers.get("Cookie")).toBe("eventhub_session=owner-session");
        return response(order, 200);
      },
    });
    expect(api.getBookingOrder).toBeTypeOf("function");
    await expect(api.getBookingOrder(orderId)).resolves.toEqual(order);
  },
);

it("reads terminal orders but does not admit them as original command acceptances", async () => {
  const original = readOrder(held, paidPrice);
  const expired = { ...original, state: { ...held, status: "expired" }, allowedActions: [] };
  const cancelled = { ...original, state: { status: "cancelled" }, allowedActions: [] };
  const replies = [expired, cancelled];
  const api = createBrowserClient({ baseURL, fetch: async () => response(replies.shift(), 200) });
  await expect(api.getBookingOrder(orderId)).resolves.toEqual(expired);
  await expect(api.getBookingOrder(orderId)).resolves.toEqual(cancelled);
  for (const order of [expired, cancelled]) {
    expect(schemas.bookingAcceptanceSchema.safeParse(order).success).toBe(false);
  }
});

it("reports admission throttling as a problem without resending the command", async () => {
  let calls = 0;
  const api = createBrowserClient({
    baseURL,
    fetch: async () => {
      calls++;
      return response(
        {
          type: "about:blank",
          title: "Too Many Requests",
          status: 429,
          code: "RATE_LIMITED",
          requestId,
        },
        429,
        { "Retry-After": "50" },
      );
    },
  });
  await expect(api.createBookingOrder(input, commandOptions)).rejects.toMatchObject({
    kind: "problem",
    status: 429,
    problem: { code: "RATE_LIMITED" },
  });
  expect(calls).toBe(1);
});

it("preserves only the validated new quote on a price conflict, including the exact payment ceiling", async () => {
  const currentPrice = { unitPriceMinor: 33333333333, totalMinor: 99999999999, currency: "RUB" };
  const api = createBrowserClient({
    baseURL,
    fetch: async () =>
      response(
        {
          type: "about:blank",
          title: "Price changed",
          code: "PRICE_CHANGED",
          status: 409,
          requestId,
          currentPrice: { ...currentPrice, privateField: "do not copy" },
          debug: "do not copy",
        },
        409,
      ),
  });
  const error = await api
    .createBookingOrder(input, commandOptions)
    .catch((error: unknown) => error);
  expect(error).toMatchObject({
    kind: "problem",
    status: 409,
    requestId,
    problem: { code: "PRICE_CHANGED" },
    currentPrice,
  });
  expect(JSON.stringify(error)).not.toContain("do not copy");
});

it.each([
  undefined,
  { ...paidPrice, totalMinor: 100000000000 },
  { ...paidPrice, currency: "USD" },
  { ...paidPrice, totalMinor: 75000.5 },
])("rejects incomplete or invalid price-change information: %j", async (currentPrice) => {
  const api = createBrowserClient({
    baseURL,
    fetch: async () =>
      response(
        {
          type: "about:blank",
          title: "Price changed",
          code: "PRICE_CHANGED",
          status: 409,
          requestId,
          currentPrice,
        },
        409,
      ),
  });
  await expect(api.createBookingOrder(input, commandOptions)).rejects.toMatchObject({
    kind: "schema",
    status: 409,
    requestId,
  });
});

it.each([
  [400, "INVALID_REQUEST"],
  [401, "AUTHENTICATION_REQUIRED"],
  [403, "EMAIL_VERIFICATION_REQUIRED"],
  [403, "forbidden"],
  [404, "EVENT_NOT_FOUND"],
  [409, "BOOKING_CLOSED"],
  [409, "INSUFFICIENT_CAPACITY"],
  [409, "ATTENDEE_ALREADY_REGISTERED"],
  [409, "IDEMPOTENCY_KEY_REUSED"],
  [409, "COMMAND_IN_PROGRESS"],
  [413, "REQUEST_TOO_LARGE"],
  [422, "VALIDATION_FAILED"],
  [422, "ORDER_TOTAL_TOO_HIGH"],
  [503, "BOOKING_UNAVAILABLE"],
  [500, "INTERNAL_ERROR"],
])(
  "reports booking rejection %s %s without mutation retries or arbitrary extensions",
  async (status, code) => {
    let calls = 0;
    const api = createBrowserClient({
      baseURL,
      fetch: async () => {
        calls++;
        return response(
          {
            type: "about:blank",
            title: "Rejected",
            code,
            status,
            requestId,
            currentPrice: paidPrice,
          },
          status,
        );
      },
    });
    const error = await api
      .createBookingOrder(input, commandOptions)
      .catch((error: unknown) => error);
    expect(error).toMatchObject({ kind: "problem", status, problem: { code } });
    expect(error).not.toHaveProperty("currentPrice");
    expect(calls).toBe(1);
  },
);

it.each([
  [400, "INVALID_REQUEST"],
  [401, "AUTHENTICATION_REQUIRED"],
  [404, "ORDER_NOT_FOUND"],
  [500, "INTERNAL_ERROR"],
])("reports a safe read error %s %s", async (status, code) => {
  const api = createBrowserClient({
    baseURL,
    fetch: async () =>
      response({ type: "about:blank", title: "Rejected", code, status, requestId }, status),
  });
  await expect(api.getBookingOrder(orderId)).rejects.toMatchObject({
    kind: "problem",
    status,
    problem: { code },
  });
});

it("rejects a create result under the wrong HTTP status or without a valid hold", async () => {
  for (const [state, status, headers] of [
    [held, 200, {}],
    [{ status: "held" }, 201, {}],
    [{ ...held, holdExpiresAt: "2026-11-24T18:15:00" }, 201, {}],
    [held, 201, { "Cache-Control": "public" }],
  ] as const) {
    const api = createBrowserClient({
      baseURL,
      fetch: async () => response({ ...accepted, state, price: paidPrice }, status, headers),
    });
    await expect(api.createBookingOrder(input, commandOptions)).rejects.toMatchObject({
      kind: "schema",
    });
  }
});

it("requires noindex on server-side order responses", async () => {
  const api = createServerClient({
    baseURL,
    fetch: async () => response(readOrder(confirmed, freePrice), 200, { "X-Robots-Tag": "" }),
  });
  await expect(api.getBookingOrder(orderId)).rejects.toMatchObject({ kind: "schema" });
});

it("rejects a result for an unexpected read status or with unknown actions", async () => {
  for (const [order, status] of [
    [readOrder(confirmed, freePrice), 201],
    [{ ...readOrder(confirmed, freePrice), allowedActions: ["overridePayment"] }, 200],
  ] as const) {
    const api = createBrowserClient({ baseURL, fetch: async () => response(order, status) });
    await expect(api.getBookingOrder(orderId)).rejects.toMatchObject({ kind: "schema" });
  }
});
