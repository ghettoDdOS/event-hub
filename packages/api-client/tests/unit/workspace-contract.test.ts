import { createServerClient } from "@eventhub/api-client";
import * as schemas from "@eventhub/api-client/schemas";
import { expect, it } from "vitest";

const id = "8053e469-af29-48bf-9e92-9cd22e805a62";
const at = "2026-11-24T18:00:00Z";
const personal = { orderId: id, eventId: id, status: "cancelled", createdAt: at };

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
  ]) {
    variant = invalid;
    await expect(api.getOperationDiagnostics(id)).rejects.toMatchObject({ kind: "schema" });
  }
});
