import { readFile } from "node:fs/promises";

export function reconcileLoad(evidence, db, gateway) {
  const { event, raceEvent, prices, rows, race } = evidence;
  if (
    !event ||
    !raceEvent ||
    event === raceEvent ||
    !Number.isSafeInteger(prices?.load) ||
    prices.load <= 0 ||
    !Number.isSafeInteger(prices?.race) ||
    prices.race < 0 ||
    !Array.isArray(rows) ||
    !rows.length ||
    !race?.orderId ||
    race.remainingPlaces !== 0
  ) {
    throw new Error("Missing load or last-place evidence.");
  }
  const expected = new Map();
  const summary = { load: { orders: 0, occupied: 0 }, race: { orders: 0, occupied: 0 } };
  function add(id, places, kind, eventId, price) {
    const total = price * places;
    if (
      typeof id !== "string" ||
      !id ||
      expected.has(id) ||
      ![1, 2].includes(places) ||
      !Number.isSafeInteger(total)
    ) {
      throw new Error("Invalid or duplicate accepted order in load evidence.");
    }
    expected.set(id, { event: eventId, places, total });
    summary[kind].orders++;
    summary[kind].occupied += places;
  }
  for (const { orderId, places } of rows) {
    if (orderId !== null) add(orderId, places, "load", event, prices.load);
  }
  add(race.orderId, 1, "race", raceEvent, prices.race);
  if (summary.load.occupied > 800 || summary.load.orders === 0) {
    throw new Error("Load occupancy is outside the expected range.");
  }

  const orders = new Map(db.orders.map((order) => [order.id, order]));
  if (
    orders.size !== db.orders.length ||
    orders.size !== expected.size ||
    [...expected].some(([id, { event, places, total }]) => {
      const actual = orders.get(id);
      return (
        actual?.event !== event ||
        actual.total !== total ||
        actual.status !== (total > 0 ? "held" : "confirmed") ||
        actual.receipts !== 1 ||
        [actual.places, actual.registrations, actual.active, actual.periods].some(
          (count) => count !== places,
        )
      );
    })
  ) {
    throw new Error("PostgreSQL orders or occupancy do not match accepted commands.");
  }

  const paid = [...expected].filter(([, { total }]) => total > 0);
  const providerEntries = Object.values(gateway.payments);
  const provider = new Map(providerEntries.map((payment) => [payment.id, payment]));
  const payments = new Map(db.payments.map((payment) => [payment.order, payment]));
  if (
    providerEntries.length !== paid.length ||
    provider.size !== paid.length ||
    db.payments.length !== paid.length ||
    payments.size !== paid.length ||
    paid.some(([order, { total }]) => {
      const local = payments.get(order);
      const remote = provider.get(local?.id);
      return (
        !local?.id ||
        local.amount !== total ||
        local.stage !== "verified" ||
        local.status !== "pending" ||
        remote?.metadata?.order_id !== order ||
        remote.amount !== total ||
        remote.status !== "pending" ||
        remote.refunded !== 0
      );
    })
  ) {
    throw new Error("PostgreSQL and provider payment ledgers do not match accepted orders.");
  }
  if (db.refunds !== 0 || Object.keys(gateway.refunds).length !== 0) {
    throw new Error("Refunds are not expected in a booking-only load run.");
  }
  return { ...summary, paymentIntents: paid.length, charges: 0, refunds: 0 };
}

if (import.meta.main) {
  try {
    if (process.argv.length !== 5)
      throw new Error("Expected evidence, PostgreSQL and gateway JSON.");
    const snapshots = await Promise.all(
      process.argv.slice(2).map(async (path) => JSON.parse(await readFile(path, "utf8"))),
    );
    console.log(JSON.stringify(reconcileLoad(...snapshots), null, 2));
  } catch (error) {
    console.error(
      error instanceof SyntaxError || error instanceof TypeError || error.code
        ? "Could not read the three reconciliation snapshots."
        : error.message,
    );
    process.exitCode = 1;
  }
}
