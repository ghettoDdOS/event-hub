import assert from "node:assert/strict";
import { test } from "node:test";

import { reconcileLoad } from "./reconcile.mjs";

const evidence = {
  event: "load",
  raceEvent: "race",
  prices: { load: 19900, race: 0 },
  rows: [
    { orderId: "paid", places: 2 },
    { orderId: null, places: 1 },
  ],
  race: { orderId: "last", remainingPlaces: 0 },
};
const db = {
  orders: [
    {
      id: "paid",
      event: "load",
      total: 39800,
      places: 2,
      registrations: 2,
      active: 2,
      periods: 2,
      receipts: 1,
      status: "held",
    },
    {
      id: "last",
      event: "race",
      total: 0,
      places: 1,
      registrations: 1,
      active: 1,
      periods: 1,
      receipts: 1,
      status: "confirmed",
    },
  ],
  payments: [
    { order: "paid", id: "gateway-id", amount: 39800, status: "pending", stage: "verified" },
  ],
  refunds: 0,
};
const charge = {
  id: "gateway-id",
  metadata: { order_id: "paid" },
  amount: 39800,
  status: "pending",
  refunded: 0,
};
const gateway = { payments: { first: charge }, refunds: {} };

test("reconciles load and last-place outcomes without counting payment intents as charges", () => {
  assert.deepEqual(reconcileLoad(evidence, db, gateway), {
    load: { orders: 1, occupied: 2 },
    race: { orders: 1, occupied: 1 },
    paymentIntents: 1,
    charges: 0,
    refunds: 0,
  });
});

test("rejects extra orders, misplaced occupancy and a second receipt on replay", () => {
  for (const orders of [
    [...db.orders, { ...db.orders[0], id: "not-an-api-success" }],
    [
      { ...db.orders[0], periods: 3 },
      { ...db.orders[1], periods: 0 },
    ],
    [db.orders[0], { ...db.orders[1], receipts: 2 }],
  ]) {
    assert.throws(() => reconcileLoad(evidence, { ...db, orders }, gateway), /orders or occupancy/);
  }
});

test("rejects pending retries, duplicate provider effects and mismatch with PostgreSQL", () => {
  for (const wrong of [
    { ...gateway, payments: { first: charge, second: { ...charge, id: "another" } } },
    { ...gateway, payments: { first: { ...charge, amount: 39801 } } },
    { ...gateway, payments: { first: { ...charge, status: "succeeded" } } },
  ]) {
    assert.throws(() => reconcileLoad(evidence, db, wrong), /payment ledgers/);
  }
  assert.throws(
    () =>
      reconcileLoad(
        evidence,
        { ...db, payments: [{ ...db.payments[0], stage: "started" }] },
        gateway,
      ),
    /payment ledgers/,
  );
  assert.throws(() => reconcileLoad(evidence, { ...db, refunds: 1 }, gateway), /Refunds/);
});
