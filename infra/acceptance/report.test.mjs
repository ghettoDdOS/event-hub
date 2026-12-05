import assert from "node:assert/strict";
import { test } from "node:test";

import { summarizeLoad } from "./report.mjs";

test("keeps capacity refusals, server errors and transport failures separate", () => {
  const rows = [
    {
      user: 1,
      webOk: true,
      webMs: 200,
      orderMs: 900,
      orderStatus: 201,
      orderId: "one",
      noCapacity: false,
      places: 2,
    },
    {
      user: 2,
      webOk: true,
      webMs: 1_100,
      orderMs: 16,
      orderStatus: 409,
      orderId: null,
      noCapacity: true,
      places: 1,
    },
    {
      user: 3,
      webOk: false,
      webMs: 2_100,
      orderMs: 100,
      orderStatus: 503,
      orderId: null,
      noCapacity: false,
      places: 1,
    },
    {
      user: 4,
      webOk: true,
      webMs: 800,
      orderMs: 5_000,
      orderStatus: null,
      orderId: null,
      noCapacity: false,
      places: 1,
    },
    {
      user: 5,
      webOk: true,
      webMs: 700,
      orderMs: 2_100,
      orderStatus: 201,
      orderId: "two",
      noCapacity: false,
      places: 1,
    },
  ];

  const result = summarizeLoad({ rows });
  assert.deepEqual(result.booking, {
    accepted: 2,
    acceptedPlaces: 3,
    duplicateAcceptedIds: 0,
    noCapacity: 1,
    transportFailure: 1,
    unexpectedHttp: 1,
    serverErrors: 1,
    serverErrorRate: 0.2,
    acceptedP95Ms: 2100,
  });
  assert.deepEqual(result.web, { successful: 4, failed: 1, successfulP95Ms: 1100 });
  assert.deepEqual(result.localTargets, {
    webP95: false,
    acceptedOrderP95: false,
    bookingServerErrorRate: false,
  });
  assert.doesNotMatch(JSON.stringify(result), /"one"|"two"/);
});

test("does not give a passing latency target when there were no successful samples", () => {
  const row = {
    user: 1,
    webOk: false,
    webMs: 2,
    orderMs: 1,
    orderStatus: 201,
    orderId: null,
    noCapacity: false,
    places: 1,
  };
  const result = summarizeLoad({ rows: [row] });
  assert.equal(result.web.successfulP95Ms, null);
  assert.equal(result.booking.acceptedP95Ms, null);
  assert.equal(result.booking.unexpectedHttp, 1);
  assert.equal(result.localTargets.webP95, null);
  assert.equal(result.localTargets.acceptedOrderP95, null);
  assert.throws(() => summarizeLoad({ rows: [row, row] }), /Invalid load evidence/);
  assert.throws(() => summarizeLoad({ rows: [] }), /Invalid load evidence/);
});

test("does not round away a latency threshold violation", () => {
  const result = summarizeLoad({
    rows: [
      {
        user: 1,
        webOk: true,
        webMs: 1000.1,
        orderMs: 2000.1,
        orderStatus: 201,
        orderId: "test-order",
        noCapacity: false,
        places: 1,
      },
    ],
  });
  assert.equal(result.localTargets.webP95, false);
  assert.equal(result.localTargets.acceptedOrderP95, false);
});
