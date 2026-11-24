import * as schemas from "@eventhub/api-client/schemas";
import type { OrderPaymentStatus } from "@eventhub/api-client/types";
import { expect, it } from "vitest";

const orderId = "8053e469-af29-48bf-9e92-9cd22e805a62";
const eventId = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";
const paymentId = "c7d09f31-9c3b-455e-a6a3-7f67ee7e5f75";
const serverNow = "2026-11-24T18:00:00Z";
const holdExpiresAt = "2026-11-24T18:15:00Z";

it("keeps preparation and uncertain outcomes separate from payment and redirection", () => {
  const status = schemas.getOrderPaymentStatus200Schema;
  expect(status).toBeDefined();
  const base = { orderId, serverNow, holdExpiresAt };
  for (const state of [
    "preparing",
    "reconciling",
    "succeeded",
    "canceled",
    "unavailable",
  ] as const) {
    const result: OrderPaymentStatus = { ...base, state: { status: state } };
    expect(status.parse(result)).toEqual(result);
  }
  const awaiting = {
    status: "awaitingPayment",
    redirectUrl: `https://gateway.example.test/pay/${paymentId}`,
  };
  expect(status.parse({ ...base, state: awaiting })).toEqual({ ...base, state: awaiting });
  expect(status.safeParse({ ...base, state: { status: "awaitingPayment" } }).success).toBe(false);
  expect(
    status.safeParse({ ...base, state: { ...awaiting, redirectUrl: "javascript:alert(1)" } })
      .success,
  ).toBe(false);
});

it("models the exact gateway header names and validates a signed refund payload shape", () => {
  const headers = schemas.receiveGatewayNotificationHeadersSchema;
  expect(headers).toBeDefined();
  const valid = {
    "X-Gateway-Event-Id": eventId,
    "X-Gateway-Signature": `sha256=${"a".repeat(64)}`,
  };
  expect(headers.parse(valid)).toEqual(valid);
  expect(
    headers.safeParse({ ...valid, "X-Gateway-Signature": `sha256=${"a".repeat(63)}` }).success,
  ).toBe(false);

  const body = schemas.receiveGatewayNotificationBodySchema;
  const refund = {
    id: eventId,
    type: "notification",
    event: "refund.succeeded",
    created_at: serverNow,
    object: {
      id: orderId,
      payment_id: paymentId,
      status: "succeeded",
      amount: { value: "10.00", currency: "RUB" },
      description: null,
      created_at: serverNow,
    },
  };
  expect(body.parse(refund)).toEqual(refund);
  expect(body.safeParse({ ...refund, event: "payment.succeeded" }).success).toBe(false);
});
