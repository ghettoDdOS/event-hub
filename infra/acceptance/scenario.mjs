import { setTimeout as sleep } from "node:timers/promises";

export const loadProfile = Object.freeze({
  users: 5_000,
  capacity: 800,
  arrivalMs: 175_000,
  windowMs: 180_000,
});

export function eventhubOrigins(value) {
  const match = /^https:\/\/eventhub\.([a-z0-9]+(?:[.-][a-z0-9]+)*\.test):([1-9]\d{0,4})$/.exec(
    value ?? "",
  );
  if (!match || Number(match[2]) > 65535 || match[2] === "443") {
    throw new Error(
      "An isolated HTTPS origin (eventhub.<name>.test and explicit non-443 port) is required.",
    );
  }
  const [, domain, port] = match;
  return {
    web: value,
    api: `https://api.eventhub.${domain}:${port}`,
    cms: `https://cms.${domain}:${port}`,
  };
}

export function requireEventPage(response, title) {
  if (
    response.status !== 200 ||
    !response.headers?.["content-type"]?.startsWith("text/html") ||
    !response.text.includes(`<h1>${title}</h1>`)
  ) {
    throw new Error("Web did not render the expected event heading.");
  }
}

export async function checkReadiness(client, titles) {
  const [live, ready, cms, ru, en] = await Promise.all([
    client.live(),
    client.ready(),
    client.cms(),
    client.page("ru"),
    client.page("en"),
  ]);
  if (live.status !== 204 || ready.status !== 200 || ready.json?.status !== "ready") {
    throw new Error("API failed liveness or readiness.");
  }
  if (cms.status !== 200 || !cms.text.includes("USER_LOGIN")) {
    throw new Error("CMS did not serve the Bitrix administrator login.");
  }
  requireEventPage(ru, titles.ru);
  requireEventPage(en, titles.en);
}

export async function checkOpening(sample, opening, { pause = () => sleep(200) } = {}) {
  const start = performance.now();
  let closedMs;
  do {
    const sentAt = performance.now();
    const snapshot = await sample();
    const offset = Date.parse(snapshot.serverNow) - opening;
    if (
      !Number.isFinite(offset) ||
      Date.parse(snapshot.registrationOpensAt) !== opening ||
      snapshot.remainingPlaces !== loadProfile.capacity
    ) {
      throw new Error("Unexpected registration time or initial capacity.");
    }
    if (offset < 0 && snapshot.registrationState === "notOpen") {
      closedMs = offset;
    } else if (offset >= 0 && snapshot.registrationState === "open") {
      if (closedMs === undefined) throw new Error("No closed state observed before opening.");
      if (offset > 2_000) throw new Error("Opening was not observed within 2 seconds.");
      return { closedMs, openMs: offset, sentAt };
    } else {
      throw new Error("Registration state did not match the announced opening.");
    }
    await pause();
  } while (performance.now() - start < 120_000);
  throw new Error("Opening exceeded the observation deadline.");
}

const noSeat = (response) =>
  response?.status === 409 && response.json?.code === "INSUFFICIENT_CAPACITY";
const orderId = (response) =>
  response?.status === 201 && typeof response.json?.orderId === "string" && response.json.orderId;

async function observe(now, started, send) {
  try {
    const result = await send();
    return { ms: now() - started, result, ok: true };
  } catch {
    return { ms: now() - started };
  }
}

const status = (sample) => sample.result?.status ?? null;

export async function runLoad({
  accounts,
  arrivalMs,
  windowMs,
  startOffsetMs = 0,
  visit,
  book,
  now = () => performance.now(),
  waitUntil = (due) => sleep(Math.max(0, due - now())),
}) {
  const start = now() - startOffsetMs;
  const rows = await Promise.all(
    accounts.map(async (account, i) => {
      const dueMs = (arrivalMs * i) / accounts.length;
      await waitUntil(start + dueMs);
      const visitStarted = now();
      const page = await observe(now, visitStarted, () => visit(account, i));
      const orderStarted = now();
      const places = (i + 1) % 100 === 0 ? 2 : 1;
      const order = await observe(now, orderStarted, () => book(account, places, i));
      const accepted = orderId(order.result) || null;
      return {
        user: i + 1,
        places,
        dueMs,
        visitStartMs: visitStarted - start,
        orderStartMs: orderStarted - start,
        webMs: page.ms,
        orderMs: order.ms,
        orderStatus: status(order),
        webOk: page.ok === true,
        noCapacity: noSeat(order.result),
        orderId: accepted,
      };
    }),
  );
  const accepted = rows.filter((row) => row.orderId);
  const noCapacity = rows.filter((row) => row.noCapacity).length;
  return {
    rows,
    attempted: rows.length,
    attemptedInWindow: rows.filter((row) => row.orderStartMs >= 0 && row.orderStartMs < windowMs)
      .length,
    accepted: accepted.map((row) => row.orderId),
    acceptedPlaces: accepted.reduce((sum, row) => sum + row.places, 0),
    noCapacity,
    unexpectedVisits: rows.filter((row) => !row.webOk).length,
    unexpectedOrders: rows.length - accepted.length - noCapacity,
  };
}

export function loadAcceptance(result, users = loadProfile.users) {
  return {
    profile:
      result.rows.length === users &&
      result.attemptedInWindow === users &&
      result.rows.every(
        ({ dueMs, visitStartMs }) => visitStartMs >= dueMs - 5 && visitStartMs - dueMs <= 1_000,
      ),
    capacity:
      result.acceptedPlaces === loadProfile.capacity &&
      new Set(result.accepted).size === result.accepted.length &&
      result.noCapacity > 0,
    noUnexpectedOutcomes: result.unexpectedVisits === 0 && result.unexpectedOrders === 0,
  };
}

export async function raceLastPlace({ availability, book }) {
  if ((await availability()).remainingPlaces !== 1)
    throw new Error("Race requires one free place.");
  if (!noSeat(await book(0, 2, "group")) || (await availability()).remainingPlaces !== 1) {
    throw new Error("The group was not rejected atomically.");
  }
  const outcomes = await Promise.all([book(0, 1, "single"), book(1, 1, "single")]);
  const winner = outcomes.findIndex(orderId);
  if (winner < 0 || !noSeat(outcomes[1 - winner])) {
    throw new Error("Expected one winner and one capacity rejection.");
  }
  const accepted = outcomes[winner].json.orderId;
  if (orderId(await book(winner, 1, "single")) !== accepted) {
    throw new Error("The winning command did not replay the same order.");
  }
  const { remainingPlaces } = await availability();
  if (remainingPlaces !== 0) throw new Error("The last place was not occupied.");
  return { orderId: accepted, remainingPlaces };
}
