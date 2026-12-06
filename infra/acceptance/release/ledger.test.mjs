import assert from "node:assert/strict";
import { test } from "node:test";

import { reconcile } from "./probe.mjs";

const expected = [
  { orderId: "blue", places: 1, totalMinor: 19_900 },
  { orderId: "green", places: 2, totalMinor: 39_800 },
];
const db = {
  orders: 2,
  acceptedIds: ["blue", "green"],
  bookingReceipts: 2,
  active: 3,
  openPeriods: 3,
  distinctEmails: 3,
  unpublishedPaymentWork: 0,
  unsupported: 0,
  outboxVersions: [1],
  payments: [
    ["provider-1", "blue", 19_900, "pending"],
    ["provider-2", "green", 39_800, "pending"],
  ],
  refunds: null,
};
const payment = (id, order_id, amount) => ({
  id,
  metadata: { order_id },
  amount,
  status: "pending",
});
const provider = {
  payments: {
    first: payment("provider-1", "blue", 19_900),
    second: payment("provider-2", "green", 39_800),
  },
  refunds: {},
};

test("reconciles command IDs, occupied places and both payment ledgers", () => {
  assert.deepEqual(reconcile(expected, db, provider), { orders: 2, occupied: 3, payments: 2 });
  assert.throws(() => reconcile(expected, { ...db, active: 2 }, provider), /occupancy/);
  assert.throws(
    () => reconcile(expected, { ...db, acceptedIds: ["blue", "other"] }, provider),
    /orders/,
  );
});

test("rejects duplicated, unmatched or incorrect provider effects", () => {
  for (const wrong of [
    { ...provider.payments, extra: payment("provider-3", "green", 39_800) },
    { ...provider.payments, second: payment("provider-2", "green", 39_799) },
    { ...provider.payments, second: payment("provider-1", "green", 39_800) },
    { ...provider.payments, second: payment("provider-2", "green", { value: "398.00" }) },
  ]) {
    assert.throws(() => reconcile(expected, db, { ...provider, payments: wrong }), /payment/);
  }
});
