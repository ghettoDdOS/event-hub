import { createBrowserClient } from "@eventhub/api-client";
import * as schemas from "@eventhub/api-client/schemas";
import { expect, it } from "vitest";

const orderId = "8053e469-af29-48bf-9e92-9cd22e805a62";
const registrationId = "c7d09f31-9c3b-455e-a6a3-7f67ee7e5f75";
const cancellationId = "deaa4907-9c0c-4cee-9664-762a3e79252e";
const whole = { scope: "whole" } as const;
const selected = { scope: "selected" as const, registrationIds: [registrationId] };
const released = {
  cancellationId,
  orderId,
  cancelledAt: "2026-11-24T18:00:00Z",
  releasedRegistrationIds: [registrationId],
  refund: { status: "processing" },
};

it("accepts only whole or bounded selected cancellation intents", () => {
  const schema = schemas.cancelBookingOrderBodySchema;
  expect(schema).toBeDefined();
  expect(schema.parse(whole)).toEqual(whole);
  expect(schema.parse(selected)).toEqual(selected);
  for (const invalid of [
    { ...whole, registrationIds: [registrationId] },
    { scope: "selected", registrationIds: [] },
    { scope: "selected", registrationIds: Array(4).fill(registrationId) },
    { ...selected, refund: "force" },
    { ...selected, registrationIds: ["not-an-id"] },
  ]) {
    expect(schema.safeParse(invalid).success).toBe(false);
  }
});

it("models already released places separately from the accepted refund decision", () => {
  const schema = schemas.cancelBookingOrderStatus200Schema;
  for (const status of [
    "processing",
    "awaitingPaymentResolution",
    "notEligible",
    "notApplicable",
  ]) {
    const accepted = { ...released, refund: { status } };
    expect(schema.parse(accepted)).toEqual(accepted);
  }
  expect(schema.safeParse({ ...released, refund: { status: "succeeded" } }).success).toBe(false);
  expect(schema.safeParse({ ...released, releasedRegistrationIds: [] }).success).toBe(false);
  expect(
    schema.safeParse({ ...released, refund: { status: "processing", providerId: "secret" } })
      .success,
  ).toBe(false);
});

it("replays cancellation explicitly with the original key and rejects a wrong success status", async () => {
  const requests: Request[] = [];
  const client = createBrowserClient({
    baseURL: "https://api.example.test",
    fetch: async (request) => {
      requests.push(request);
      if (requests.length === 1) throw new Error("response lost");
      return new Response(JSON.stringify(released), {
        status: requests.length === 3 ? 202 : 200,
        headers: {
          "Content-Type": "application/json",
          "Cache-Control": "no-store",
          "X-Request-ID": "cancellation-fixture",
        },
      });
    },
  });
  const options = { csrfToken: "csrf-fixture", idempotencyKey: "cancel.intent~1" };
  expect(client.cancelBookingOrder).toBeTypeOf("function");
  await expect(client.cancelBookingOrder(orderId, selected, options)).rejects.toMatchObject({
    kind: "network",
  });
  expect(requests).toHaveLength(1);
  await expect(client.cancelBookingOrder(orderId, selected, options)).resolves.toEqual(released);
  await expect(client.cancelBookingOrder(orderId, selected, options)).rejects.toMatchObject({
    kind: "schema",
  });
  for (const request of requests) {
    expect(request.url).toBe(`https://api.example.test/api/orders/${orderId}/cancellations`);
    expect(request.method).toBe("POST");
    expect(request.headers.get("Idempotency-Key")).toBe(options.idempotencyKey);
    expect(request.headers.get("X-CSRF-Token")).toBe(options.csrfToken);
    expect(await request.json()).toEqual(selected);
  }
});

it("previews without a command key and requires the original token for conditional confirmation", async () => {
  const preview = {
    previewToken: "bound.preview-1",
    registrationIds: [registrationId],
    refund: released.refund,
  };
  const requests: Request[] = [];
  const client = createBrowserClient({
    baseURL: "https://api.example.test",
    fetch: async (request) => {
      requests.push(request);
      return Response.json(requests.length === 1 ? preview : released, {
        headers: { "Cache-Control": "no-store", "X-Request-ID": "cancellation-preview-fixture" },
      });
    },
  });
  const csrfToken = "csrf-fixture";
  await expect(
    client.previewBookingCancellation(orderId, selected, { csrfToken }),
  ).resolves.toEqual(preview);
  const options = {
    csrfToken,
    idempotencyKey: "confirm.intent-1",
    previewToken: preview.previewToken,
  };
  await expect(
    client.confirmBookingCancellation(orderId, selected, { ...options, previewToken: "" }),
  ).rejects.toMatchObject({ kind: "schema" });
  await expect(client.confirmBookingCancellation(orderId, selected, options)).resolves.toEqual(
    released,
  );
  expect(requests.map((request) => new URL(request.url).pathname)).toEqual([
    `/api/orders/${orderId}/cancellation-previews`,
    `/api/orders/${orderId}/cancellations`,
  ]);
  expect(requests[0]?.headers.get("Idempotency-Key")).toBeNull();
  expect(requests[0]?.headers.get("Cancellation-Preview")).toBeNull();
  expect(requests[1]?.headers.get("Idempotency-Key")).toBe(options.idempotencyKey);
  expect(requests[1]?.headers.get("Cancellation-Preview")).toBe(preview.previewToken);
  for (const request of requests) {
    expect(request.headers.get("X-CSRF-Token")).toBe(csrfToken);
    expect(await request.json()).toEqual(selected);
  }
});
