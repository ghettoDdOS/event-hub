import assert from "node:assert/strict";
import { test } from "node:test";
import { setImmediate } from "node:timers/promises";

import {
  checkOpening,
  checkReadiness,
  eventhubOrigins,
  loadAcceptance,
  loadProfile,
  raceLastPlace,
  runLoad,
} from "./scenario.mjs";

test("derives only the three isolated product origins on a single explicit port", () => {
  assert.deepEqual(eventhubOrigins("https://eventhub.acceptance.test:18443"), {
    web: "https://eventhub.acceptance.test:18443",
    api: "https://api.eventhub.acceptance.test:18443",
    cms: "https://cms.acceptance.test:18443",
  });
  for (const origin of [
    "https://eventhub.example.com:18443",
    "https://eventhub.acceptance.test",
    "https://user@eventhub.acceptance.test:18443",
    "https://eventhub.acceptance.test:18443/path",
    "http://eventhub.acceptance.test:18443",
  ]) {
    assert.throws(() => eventhubOrigins(origin), /isolated HTTPS origin/);
  }
});

test("a successful health status without the expected application response fails readiness", async () => {
  const checks = {
    live: async () => ({ status: 204 }),
    ready: async () => ({ status: 200, json: { status: "ready" } }),
    cms: async () => ({ status: 200, text: '<input name="USER_LOGIN">' }),
    page: async (locale) => ({
      status: 200,
      text: `<h1>Acceptance ${locale}</h1>`,
      headers: { "content-type": "text/html; charset=utf-8" },
    }),
  };
  const titles = { ru: "Acceptance ru", en: "Acceptance en" };
  await checkReadiness(checks, titles);
  await assert.rejects(
    checkReadiness({ ...checks, cms: async () => ({ status: 200, text: "OK" }) }, titles),
    /CMS/,
  );
  await assert.rejects(
    checkReadiness({ ...checks, page: async () => ({ status: 200, text: "error" }) }, titles),
    /Web/,
  );
});

test("schedules the full cohort without waiting for older visits and attempts once per account", async () => {
  const accounts = Array.from({ length: 5_000 }, (_, i) => i);
  let time = 0;
  const scheduled = [];
  const visited = new Set();
  const booked = new Set();
  let free = 800;
  let releaseFirst;
  const firstVisit = new Promise((resolve) => (releaseFirst = resolve));
  const running = runLoad({
    accounts,
    ...loadProfile,
    now: () => time,
    waitUntil: (due) => new Promise((resolve) => scheduled.push([due, resolve])),
    visit: async (account) => {
      visited.add(account);
      if (account === 0) await firstVisit;
    },
    book: async (account, size) => {
      assert.ok(visited.has(account));
      assert.ok(!booked.has(account));
      booked.add(account);
      if (size > free) return { status: 409, json: { code: "INSUFFICIENT_CAPACITY" } };
      free -= size;
      return { status: 201, json: { orderId: `order-${account}` } };
    },
  });
  for (const [due, resolve] of scheduled) {
    time = due;
    resolve();
    await setImmediate();
    if (due === 35) {
      assert.ok(booked.has(1) && !booked.has(0));
      releaseFirst();
    }
  }
  const result = await running;
  assert.equal(visited.size, 5_000);
  assert.equal(booked.size, 5_000);
  assert.equal(result.attempted, 5_000);
  assert.equal(result.accepted.length, 793);
  assert.equal(result.noCapacity, 4_207);
  assert.deepEqual(loadAcceptance(result), {
    profile: true,
    capacity: true,
    noUnexpectedOutcomes: true,
  });
  assert.equal(result.rows[1].dueMs, 35);
  assert.equal(result.rows.at(-1).dueMs, 174_965);
  assert.equal(result.rows.filter(({ places }) => places === 2).length, 50);
  assert.deepEqual(result.arrivals, {
    distinctUsers: 5_000,
    visitsInWindow: 5_000,
    ordersInWindow: 5_000,
    offScheduleVisits: 0,
    invalidJourneys: 0,
    byMinute: [
      { planned: 1_715, visits: 1_715, orders: 1_715 },
      { planned: 1_714, visits: 1_714, orders: 1_714 },
      { planned: 1_571, visits: 1_571, orders: 1_571 },
    ],
  });
  const rows = result.rows.slice();
  rows[1] = { ...rows[0] };
  assert.equal(loadAcceptance({ ...result, rows }).profile, false);
  rows[1] = { ...result.rows[1], orderStartMs: loadProfile.windowMs };
  assert.equal(loadAcceptance({ ...result, rows }).profile, false);
  rows[1] = { ...result.rows[1], orderStartMs: result.rows[1].visitStartMs - 1 };
  assert.equal(loadAcceptance({ ...result, rows }).profile, false);
});

test("records failed Web reads and late orders without classifying transport failures as sold out", async () => {
  let time = 0;
  const result = await runLoad({
    accounts: [0, 1, 2],
    arrivalMs: 150,
    windowMs: 180,
    now: () => time,
    waitUntil: async () => {},
    visit: async (account) => {
      if (account === 0) throw new Error("private response");
      if (account === 1) time = 181;
    },
    book: async (account) => {
      if (account === 1) throw new Error("private response");
      return { status: 429, json: { code: "private response" } };
    },
  });
  assert.equal(result.attempted, 3);
  assert.equal(result.attemptedInWindow, 0);
  assert.equal(result.noCapacity, 0);
  assert.equal(result.unexpectedVisits, 1);
  assert.equal(result.unexpectedOrders, 3);
  assert.equal(loadAcceptance(result, 3).profile, false);
  assert.equal(result.arrivals.visitsInWindow, 2);
  assert.equal(result.arrivals.ordersInWindow, 0);
  assert.ok(!JSON.stringify(result).includes("private response"));
});

test("requires observed closed and open states around the configured opening", async () => {
  const opening = Date.parse("2030-01-01T10:00:00Z");
  let now = opening - 500;
  const sample = async () => ({
    serverNow: new Date(now).toISOString(),
    registrationOpensAt: new Date(opening).toISOString(),
    registrationState: now < opening ? "notOpen" : "open",
    remainingPlaces: 800,
  });
  assert.equal(
    (await checkOpening(sample, opening, { pause: async () => (now += 250) })).openMs,
    0,
  );
  await assert.rejects(checkOpening(sample, opening), /before opening/);
});

test("rejects an open snapshot that reached the generator outside the opening tolerance", async () => {
  const opening = Date.parse("2030-01-01T10:00:00Z");
  let time = -200;
  await assert.rejects(
    checkOpening(
      async () => {
        const sampled = time;
        if (sampled >= 0) time += 2_100;
        return {
          serverNow: new Date(opening + sampled).toISOString(),
          registrationOpensAt: new Date(opening).toISOString(),
          registrationState: sampled < 0 ? "notOpen" : "open",
          remainingPlaces: 800,
        };
      },
      opening,
      { now: () => time, pause: async () => (time += 200) },
    ),
    /within 2 seconds/,
  );
});

test("rejects a two-place group, races two individual attempts, and replays the winner", async () => {
  let remaining = 1;
  let contenders = 0;
  let release;
  const both = new Promise((resolve) => (release = resolve));
  const accepted = { status: 201, json: { orderId: "winner" } };
  const soldOut = { status: 409, json: { code: "INSUFFICIENT_CAPACITY" } };
  const result = await raceLastPlace({
    availability: async () => ({ remainingPlaces: remaining }),
    book: async (account, places, key) => {
      if (places === 2) return soldOut;
      if (key === "single" && contenders >= 2 && account === 0) return accepted;
      if (++contenders === 2) release();
      await both;
      if (account === 1) return soldOut;
      remaining--;
      return accepted;
    },
  });
  assert.equal(result.orderId, "winner");
  assert.equal(result.remainingPlaces, 0);
});
