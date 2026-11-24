import assert from "node:assert/strict";
import { readFile, writeFile } from "node:fs/promises";
import { setTimeout as wait } from "node:timers/promises";

const origin = "https://eventhub.example.test";
const api = `https://api.${new URL(origin).hostname}`;
const gateway = "http://gateway:8080";
const eventId = "00000000-0000-4000-8000-000000000003";
const price = 19900;
const password = process.env.RELEASE_PASSWORD;
assert.match(password ?? "", /^[a-f0-9]{64}$/);
const auth = `Basic ${Buffer.from(`release-probe:${password}`).toString("base64")}`;
const read = async (name) => JSON.parse(await readFile(`/state/${name}.json`, "utf8"));
const save = (name, body) =>
  writeFile(`/state/${name}.json`, JSON.stringify(body), { mode: 0o600 });
const email = (i) => `release-${i}@probe.example.test`;

async function request(path, { method = "GET", body, session, key, base = api } = {}) {
  const headers = { Origin: origin };
  if (session?.cookie) headers.Cookie = session.cookie;
  if (session?.csrf) headers["X-CSRF-Token"] = session.csrf;
  if (key) headers["Idempotency-Key"] = key;
  if (base === gateway) headers.Authorization = auth;
  if (body) headers["Content-Type"] = "application/json";
  const res = await fetch(base + path, {
    method,
    headers,
    body: body ? JSON.stringify(body) : undefined,
    redirect: "error",
    signal: AbortSignal.timeout(17_000),
  });
  const payload = (await res.text()) || "null";
  return {
    status: res.status,
    json: res.headers.get("content-type")?.includes("json") ? JSON.parse(payload) : null,
    slot: res.headers.get("x-release-slot"),
    cookie: res.headers.getSetCookie().find((value) => value.startsWith("eventhub_session=")),
  };
}

async function expectStatus(status, path, options) {
  const res = await request(path, options);
  if (status !== res.status)
    throw new Error(`${options?.method ?? "GET"} ${path}: ${res.status} ${res.json?.code ?? ""}`);
  return res;
}

async function login(i, measure = (_name, send) => send()) {
  const seed = await measure("csrf", () => request("/api/csrf"));
  assert.equal(seed.status, 200);
  const signed = await measure("login", () =>
    request("/api/identity/session", {
      method: "POST",
      session: { cookie: seed.cookie?.split(";")[0], csrf: seed.json.token },
      body: { email: email(i), password },
    }),
  );
  assert.equal(signed.status, 200);
  assert.match(signed.cookie ?? "", /^eventhub_session=[^;]+;/);
  assert.notEqual(seed.cookie?.split(";")[0], signed.cookie.split(";")[0]);
  return { cookie: signed.cookie.split(";")[0], csrf: signed.json.csrf.token };
}

const book = (i, session) =>
  request("/api/orders", {
    method: "POST",
    key: `release-${i}`,
    session,
    body: {
      eventId,
      confirmedPriceMinor: price,
      participants: [{ name: "Probe", email: email(i) }],
    },
  });

async function prime() {
  const sessions = {};
  for (let start = 0; start < 1000; start += 40) {
    await Promise.all(
      [start, start + 10, start + 20, start + 30].map(async (i) => {
        sessions[i] = await login(i);
      }),
    );
  }
  await save("sessions", sessions);
  console.log(`Primed ${Object.keys(sessions).length} real sessions.`);
}

function percentiles(values) {
  const sorted = values.toSorted((a, b) => a - b);
  return Object.fromEntries(
    [50, 95, 99].map((p) => [
      `p${p}`,
      sorted.length ? Math.round(sorted[Math.ceil((p * sorted.length) / 100) - 1]) : null,
    ]),
  );
}

async function load(profile) {
  const old = await read("sessions");
  const durations = { catalog: [], availability: [], booking: [] };
  const buckets = {};
  const accepted = [];
  let expectedNoSeat = 0;
  let unexpected = 0;
  let serverErrors = 0;
  let requests = 0;
  let maxStartLagMs = 0;
  let latestStartMs = 0;
  async function measured(name, send) {
    const start = performance.now();
    requests++;
    try {
      const res = await send();
      const key = `${name}:${res.status}:${res.json?.code ?? "ok"}`;
      buckets[key] = (buckets[key] ?? 0) + 1;
      if (res.status >= 500) serverErrors++;
      if (Object.hasOwn(durations, name)) durations[name].push(performance.now() - start);
      return res;
    } catch (error) {
      const key = `${name}:transport:${error.name}`;
      buckets[key] = (buckets[key] ?? 0) + 1;
      throw error;
    }
  }

  const started = performance.now();
  await save("started", { at: Date.now() });
  await Promise.all(
    Array.from({ length: 5000 }, async (_, i) => {
      const due = started + (180_000 * i) / 5000;
      await wait(Math.max(0, due - performance.now()));
      const actual = performance.now();
      maxStartLagMs = Math.max(maxStartLagMs, actual - due);
      latestStartMs = Math.max(latestStartMs, actual - started);
      try {
        const catalog =
          profile === "release"
            ? `/api/events/${eventId}?locale=${i % 2 ? "en" : "ru"}`
            : `/api/events?locale=${i % 2 ? "en" : "ru"}`;
        assert.equal((await measured("catalog", () => request(catalog))).status, 200);
        if (i % 2 === 0 || i % 5 === 0)
          assert.equal(
            (await measured("availability", () => request(`/api/events/${eventId}/availability`)))
              .status,
            200,
          );
        if (i % 5 !== 0) return;
        const index = i / 5;
        const session = old[index] ?? (await login(index, measured));
        const result = await measured("booking", () => book(index, session));
        if (result.status === 201) {
          assert.equal(result.json.state.status, "held");
          accepted.push({ index, session, slot: result.slot, orderId: result.json.orderId });
          if (index % 20 === 0) {
            const replay = await measured("replay", () => book(index, session));
            assert.equal(replay.status, 201);
            assert.deepEqual(replay.json, result.json);
          }
        } else if (result.status === 409 && result.json?.code === "INSUFFICIENT_CAPACITY") {
          expectedNoSeat++;
        } else {
          unexpected++;
        }
      } catch {
        unexpected++;
      }
    }),
  );
  const slots = Object.fromEntries(
    ["blue", "green"].map((slot) => [slot, accepted.filter((visit) => visit.slot === slot).length]),
  );
  const lastGreen = Math.max(
    -1,
    ...accepted.filter(({ slot }) => slot === "green").map(({ index }) => index),
  );
  const metrics = {
    profile,
    visitors: 5000,
    startedWithinMs: Math.round(latestStartMs),
    maxStartLagMs: Math.round(maxStartLagMs),
    finishedMs: Math.round(performance.now() - started),
    requests,
    accepted: accepted.length,
    acceptedWithOldSession: accepted.filter(({ index }) => old[index]).length,
    acceptedAfterRollback: accepted.filter(
      ({ slot, index }) => slot === "blue" && index > lastGreen,
    ).length,
    noSeat: expectedNoSeat,
    unexpected,
    serverErrors,
    slots,
    latencyMs: Object.fromEntries(Object.entries(durations).map(([k, v]) => [k, percentiles(v)])),
    outcomes: buckets,
  };
  await save("accepted", accepted);
  await save("accepted-ids", accepted.map(({ orderId }) => orderId).sort());
  await save("metrics", metrics);
  console.log(JSON.stringify(metrics));
}

async function verifyReplays() {
  const accepted = await read("accepted");
  const sample = [
    ...accepted.filter(({ slot }) => slot === "green").slice(0, 5),
    ...accepted.filter(({ slot }) => slot === "blue").slice(0, 5),
  ];
  for (const { index, session, orderId } of sample) {
    assert.equal(
      (await expectStatus(200, `/api/orders/${orderId}`, { session })).json.orderId,
      orderId,
    );
    const replay = await book(index, session);
    assert.equal(replay.status, 201);
    assert.equal(replay.json.orderId, orderId);
  }
  console.log(`Replayed ${sample.length} original commands in the final slot.`);
}

async function poll(check) {
  for (let attempt = 0; attempt < 240; attempt++) {
    const result = await check();
    if (result) return result;
    await wait(1000);
  }
  throw new Error("Provider reconciliation deadline elapsed.");
}

async function settlement() {
  const accepted = await read("accepted");
  const orders = new Map(accepted.map((row) => [row.orderId, row]));
  const state = async () => (await expectStatus(200, "/_admin/state", { base: gateway })).json;
  const entries = await poll(async () => {
    const payments = Object.values((await state()).payments);
    return payments.length === accepted.length ? payments : null;
  });
  assert.equal(new Set(entries.map((p) => p.metadata.order_id)).size, accepted.length);
  assert.ok(entries.every((p) => orders.has(p.metadata.order_id)));
  const sample = entries.slice(0, 3);
  for (const p of sample) {
    const { orderId, session, index } = orders.get(p.metadata.order_id);
    await expectStatus(200, `/v1/test/payments/${p.id}/succeed`, { base: gateway, method: "POST" });
    await poll(async () => {
      const view = await expectStatus(200, `/api/orders/${orderId}`, { session });
      return view.json.state.status === "confirmed";
    });
    const options = {
      method: "POST",
      session,
      key: `release-cancel-${index}`,
      body: { scope: "whole" },
    };
    const path = `/api/orders/${orderId}/cancellations`;
    const cancel = await expectStatus(200, path, options);
    assert.deepEqual((await expectStatus(200, path, options)).json, cancel.json);
  }
  const { payments, refunds } = await poll(async () => {
    const current = await state();
    return Object.values(current.refunds).length === sample.length ? current : null;
  });
  await save("ledger", {
    payments: Object.values(payments).map(({ id, metadata, amount, status }) => [
      id,
      metadata.order_id,
      amount,
      status,
    ]),
    refunds: Object.values(refunds).map(({ id, payment_id, amount, status }) => [
      id,
      payment_id,
      amount,
      status,
    ]),
  });
  const summary = (await expectStatus(200, "/_admin/summary", { base: gateway })).json;
  assert.equal(summary.payments_total, accepted.length);
  assert.equal(summary.groups_total, accepted.length);
  assert.equal(summary.refunds_total, sample.length);
  assert.deepEqual(summary.multiple_charges, []);
  console.log(JSON.stringify({ provider: summary }));
}

const [mode, arg] = process.argv.slice(2);
switch (mode) {
  case "ready":
    await expectStatus(200, "/health/ready", {
      base: arg === "preview" ? "https://preview.eventhub.example.test" : api,
    });
    break;
  case "prime":
    await prime();
    break;
  case "load":
    await load(arg);
    break;
  case "replay":
    await verifyReplays();
    break;
  case "settle":
    await settlement();
    break;
  case "fault":
    await expectStatus(200, "/_admin/chaos", {
      method: "PUT",
      body: { timeout_rate: arg === "on" ? 1 : 0, timeout_commit_rate: 1, hang_seconds: 5 },
      base: gateway,
    });
    break;
  default:
    throw new Error("Unknown release probe command.");
}
