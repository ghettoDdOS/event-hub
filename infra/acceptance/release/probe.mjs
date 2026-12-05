import { readFile, writeFile } from "node:fs/promises";
import { setTimeout as sleep } from "node:timers/promises";
import { fileURLToPath } from "node:url";

const same = (left, right) => JSON.stringify(left) === JSON.stringify(right);
const ordered = (items) => items.toSorted((a, b) => String(a[0]).localeCompare(String(b[0])));

export function reconcile(expected, db, provider) {
  const ids = expected.map(({ orderId }) => orderId).sort();
  const occupied = expected.reduce((sum, { places }) => sum + places, 0);
  if (
    !ids.length ||
    new Set(ids).size !== ids.length ||
    !same(ids, db.acceptedIds) ||
    db.orders !== ids.length ||
    db.bookingReceipts !== ids.length
  )
    throw new Error("Accepted API orders do not match PostgreSQL orders and receipts.");
  if (db.active !== occupied || db.openPeriods !== occupied || db.distinctEmails !== occupied) {
    throw new Error("PostgreSQL occupancy does not match the accepted places.");
  }
  if (db.unpublishedPaymentWork || db.unsupported || !same(db.outboxVersions, [1])) {
    throw new Error("Unexpected payment backlog or incompatible envelope.");
  }
  const entries = Object.values(provider.payments);
  const observed = entries.map(({ id, metadata, amount, status }) => [
    id,
    metadata.order_id,
    Number.isSafeInteger(amount) ? amount : null,
    status,
  ]);
  if (
    observed.length !== ids.length ||
    new Set(observed.map(([id]) => id)).size !== ids.length ||
    !same(observed.map(([, id]) => id).sort(), ids) ||
    !same(ordered(observed), ordered(db.payments ?? [])) ||
    observed.some(
      ([, id, amount, status]) =>
        status !== "pending" ||
        expected.find(({ orderId }) => orderId === id)?.totalMinor !== amount,
    ) ||
    Object.keys(provider.refunds).length > 0 ||
    (db.refunds ?? []).length > 0
  )
    throw new Error("Provider payment ledger does not match the expected orders or PostgreSQL.");
  return { orders: ids.length, occupied, payments: entries.length };
}

const origin = "https://eventhub.release.test";
const api = "https://api.eventhub.release.test:8443";
const eventId = "00000000-0000-4000-8000-000000000003";
const price = 19_900;
const sessionPath = "/state/sessions-private.json";
const ordersPath = "/state/orders.json";
const email = (index) => `pair-release-${index}@probe.example.test`;
const load = async (path) => JSON.parse(await readFile(path, "utf8"));
const save = (path, value) => writeFile(path, JSON.stringify(value), { mode: 0o600 });

async function request(path, status, { slot, session, key, body } = {}) {
  const headers = { Origin: origin };
  if (session?.cookie) headers.Cookie = session.cookie;
  if (session?.csrf) headers["X-CSRF-Token"] = session.csrf;
  if (key) headers["Idempotency-Key"] = key;
  if (body) headers["Content-Type"] = "application/json";
  const response = await fetch(api + path, {
    headers,
    method: body ? "POST" : "GET",
    body: body && JSON.stringify(body),
    redirect: "error",
    signal: AbortSignal.timeout(6_000),
  });
  if (response.status !== status || response.headers.get("x-release-slot") !== slot) {
    throw new Error(`Unexpected API status or slot (status ${response.status}).`);
  }
  return {
    cookie: response.headers
      .getSetCookie()
      .find((value) => value.startsWith("eventhub_session="))
      ?.split(";")[0],
    json: await response.json(),
  };
}

async function login(index, password) {
  const guest = await request("/api/csrf", 200, { slot: "blue" });
  if (!guest.cookie || !guest.json?.token) throw new Error("Missing guest session.");
  const { cookie, json } = await request("/api/identity/session", 200, {
    slot: "blue",
    session: { cookie: guest.cookie, csrf: guest.json.token },
    body: { email: email(index), password },
  });
  if (
    !cookie ||
    cookie === guest.cookie ||
    !json.csrf?.token ||
    json.account?.emailVerified !== true
  ) {
    throw new Error("Verified synthetic login did not rotate the guest session.");
  }
  return { cookie, csrf: json.csrf.token, accountId: json.account.accountId };
}

async function book(index, slot, session) {
  const participants = [{ name: "Release Probe", email: email(index) }];
  if (index === 2)
    participants.push({ name: "Colleague", email: "release-colleague@probe.example.test" });
  const { json } = await request("/api/orders", 201, {
    slot,
    session,
    key: `pair-release-${index}`,
    body: { eventId, confirmedPriceMinor: price, participants },
  });
  if (
    json.eventId !== eventId ||
    json.state?.status !== "held" ||
    json.price?.totalMinor !== participants.length * price ||
    typeof json.orderId !== "string"
  ) {
    throw new Error("Booking did not return the expected paid hold.");
  }
  return {
    index,
    orderId: json.orderId,
    places: participants.length,
    totalMinor: json.price.totalMinor,
  };
}

async function verify(slot, sessions, orders) {
  for (const [index, session] of sessions.entries()) {
    const { json } = await request("/api/identity/session", 200, { slot, session });
    if (json.account?.accountId !== session.accountId)
      throw new Error("Accepted session changed owner.");
    const order = orders.find((row) => row.index === index);
    if (!order) continue;
    const viewed = await request(`/api/orders/${order.orderId}`, 200, { slot, session });
    if (
      viewed.json.orderId !== order.orderId ||
      viewed.json.participants.length !== order.places ||
      !same(await book(index, slot, session), order)
    ) {
      throw new Error("Accepted command was lost or replayed as a new order.");
    }
  }
  console.log(
    `Slot ${slot}: ${sessions.length} existing sessions, ${orders.length} accepted orders read and replayed.`,
  );
}

async function gateway(password) {
  const authorization = `Basic ${Buffer.from(`pair-release:${password}`).toString("base64")}`;
  const response = await fetch("http://gateway:8080/_admin/state", {
    headers: { authorization },
    redirect: "error",
    signal: AbortSignal.timeout(5_000),
  });
  if (response.status !== 200) throw new Error("Test gateway did not return ledger state.");
  return response.json();
}

async function main(mode, argument) {
  const password = process.env.RELEASE_SECRET;
  if (!/^[a-f0-9]{64}$/.test(password ?? ""))
    throw new Error("Missing isolated rehearsal credential.");
  if (mode === "prime") {
    const sessions = await Promise.all([0, 1, 2].map((index) => login(index, password)));
    if (new Set(sessions.map(({ accountId }) => accountId)).size !== sessions.length) {
      throw new Error("Expected distinct verified accounts.");
    }
    await save(sessionPath, sessions);
    await save(ordersPath, []);
  } else if (mode === "book" || mode === "verify") {
    const [sessions, orders] = await Promise.all([load(sessionPath), load(ordersPath)]);
    if (mode === "book") {
      const index = orders.length;
      if (index >= sessions.length) throw new Error("Synthetic cohort is exhausted.");
      orders.push(await book(index, argument, sessions[index]));
      await save(ordersPath, orders);
      console.log(`Slot ${argument} accepted command ${index + 1}.`);
    } else {
      await verify(argument, sessions, orders);
    }
  } else if (mode === "await") {
    const orders = await load(ordersPath);
    for (let attempt = 0; attempt < 30; attempt++) {
      const state = await gateway(password);
      const ids = Object.values(state.payments)
        .map((payment) => payment.metadata.order_id)
        .sort();
      if (same(ids, orders.map(({ orderId }) => orderId).sort())) return;
      await sleep(500);
    }
    throw new Error("Provider did not observe exactly one payment per accepted order.");
  } else if (mode === "reconcile") {
    const [orders, db, provider] = await Promise.all([
      load(ordersPath),
      load("/state/sql.json"),
      gateway(password),
    ]);
    const summary = reconcile(orders, db, provider);
    await save("/state/reconciliation.json", summary);
    console.log(JSON.stringify(summary));
  } else {
    throw new Error("Unsupported rehearsal probe command.");
  }
}

if (fileURLToPath(import.meta.url) === process.argv[1]) {
  try {
    await main(...process.argv.slice(2));
  } catch (error) {
    console.error(error instanceof SyntaxError ? "Invalid rehearsal JSON." : error.message);
    process.exitCode = 1;
  }
}
