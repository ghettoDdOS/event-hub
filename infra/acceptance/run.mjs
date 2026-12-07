import { open, readFile } from "node:fs/promises";
import { Agent, request as httpsRequest } from "node:https";
import { setTimeout as sleep } from "node:timers/promises";

import {
  checkOpening,
  checkReadiness,
  eventhubOrigins,
  loadAcceptance,
  loadProfile,
  raceLastPlace,
  requireEventPage,
  runLoad,
} from "./scenario.mjs";

const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i;
const syntheticEmail = /^[a-z0-9][a-z0-9_.+-]*@(?:[a-z0-9-]+\.)+test$/;

function required(name, pattern) {
  const value = process.env[`ACCEPTANCE_${name}`];
  if (!value || (pattern && !pattern.test(value))) throw new Error(`Invalid ACCEPTANCE_${name}.`);
  return value;
}

function createRequest(ca) {
  const agent = new Agent({ keepAlive: true, ca, rejectUnauthorized: true });
  return (origin, path, { method = "GET", headers = {}, body } = {}) =>
    new Promise((resolve, reject) => {
      const payload = body === undefined ? undefined : JSON.stringify(body);
      const req = httpsRequest(
        origin + path,
        {
          agent,
          family: 4,
          lookup: (_name, _options, callback) => callback(null, "127.0.0.1", 4),
          method,
          headers: payload
            ? {
                ...headers,
                "Content-Type": "application/json",
                "Content-Length": Buffer.byteLength(payload),
              }
            : headers,
          signal: AbortSignal.timeout(10_000),
        },
        async (res) => {
          try {
            const chunks = [];
            let size = 0;
            for await (const chunk of res) {
              size += chunk.length;
              if (size > 4 * 1024 * 1024) throw new Error("Response exceeded the size limit.");
              chunks.push(chunk);
            }
            const text = Buffer.concat(chunks).toString("utf8");
            const json = res.headers["content-type"]?.includes("json") ? JSON.parse(text) : null;
            resolve({ status: res.statusCode, headers: res.headers, text, json });
          } catch {
            reject(new Error("Could not read the acceptance response."));
          }
        },
      );
      req.on("error", (error) =>
        reject(new Error(`HTTPS request failed (${error.code ?? "I/O"}).`)),
      );
      req.end(payload);
    });
}

function cookie(response) {
  return response.headers["set-cookie"]
    ?.find((value) => value.startsWith("eventhub_session="))
    ?.split(";")[0];
}

async function login(api, row, index) {
  const csrf = await api("/api/csrf");
  const guest = cookie(csrf);
  if (csrf.status !== 200 || !guest || !csrf.json?.token) {
    throw new Error(`Guest session failed for synthetic user ${index + 1} (${csrf.status}).`);
  }
  const response = await api("/api/identity/session", {
    method: "POST",
    headers: { Cookie: guest, "X-CSRF-Token": csrf.json.token },
    body: { email: row.email, password: row.password },
  });
  const authenticated = cookie(response);
  if (
    response.status !== 200 ||
    response.json?.account?.emailVerified !== true ||
    !response.json.account.roles?.includes("participant") ||
    !uuid.test(response.json.account.accountId ?? "") ||
    !authenticated ||
    authenticated === guest ||
    !response.json.csrf?.token
  ) {
    throw new Error(`Verified login failed for synthetic user ${index + 1} (${response.status}).`);
  }
  return {
    email: row.email,
    id: response.json.account.accountId,
    cookie: authenticated,
    csrf: response.json.csrf.token,
  };
}

async function prime(api) {
  const file = await open(required("ACCOUNTS_FILE"), "r");
  let rows;
  try {
    const info = await file.stat();
    if (!info.isFile() || (info.mode & 0o077) !== 0 || info.size > 4 * 1024 * 1024) {
      throw new Error("Use a private regular accounts file (mode 0600, at most 4 MiB).");
    }
    try {
      rows = JSON.parse(await file.readFile("utf8"));
    } catch {
      throw new Error("Could not read the private accounts JSON.");
    }
  } finally {
    await file.close();
  }
  if (
    !Array.isArray(rows) ||
    rows.length !== loadProfile.users ||
    rows.some(
      (row) =>
        typeof row?.email !== "string" ||
        !syntheticEmail.test(row.email) ||
        typeof row.password !== "string" ||
        !row.password,
    ) ||
    new Set(rows.map(({ email }) => email)).size !== loadProfile.users
  ) {
    throw new Error("Expected 5,000 distinct synthetic .test accounts with passwords.");
  }
  const sessions = [];
  for (let i = 0; i < rows.length; i += 8) {
    const start = performance.now();
    sessions.push(
      ...(await Promise.all(rows.slice(i, i + 8).map((row, j) => login(api, row, i + j)))),
    );
    if (i + 8 < rows.length) await sleep(Math.max(0, 500 - (performance.now() - start)));
  }
  if (new Set(sessions.map(({ id }) => id)).size !== loadProfile.users) {
    throw new Error("Verified logins did not resolve to 5,000 distinct accounts.");
  }
  return sessions;
}

async function main(mode) {
  if (!["ready", "load"].includes(mode) || process.argv.length !== 3) {
    throw new Error("Usage: node infra/acceptance/run.mjs ready|load");
  }
  const origins = eventhubOrigins(required("WEB_ORIGIN"));
  const event = required("EVENT_ID", uuid);
  const titles = {
    ru: required("TITLE_RU", /^[^<>&\r\n]+$/u),
    en: required("TITLE_EN", /^[^<>&\r\n]+$/u),
  };
  const request = createRequest(await readFile(required("CA_FILE")));
  const api = (path, options) =>
    request(origins.api, path, {
      ...options,
      headers: { Origin: origins.web, ...options?.headers },
    });
  const page = (locale) => request(origins.web, `/${locale}/events/${event}`);
  const readiness = () =>
    checkReadiness(
      {
        live: () => api("/health/live"),
        ready: () => api("/health/ready"),
        cms: () => request(origins.cms, "/bitrix/admin/"),
        page,
      },
      titles,
    );
  await readiness();
  console.log("HTTPS probes: Web event (RU/EN), API live/ready, Bitrix administrator login.");
  if (mode === "ready") return;

  if (required("CONFIRM_ORIGIN") !== origins.web) {
    throw new Error("Confirm the dedicated acceptance origin in ACCEPTANCE_CONFIRM_ORIGIN.");
  }
  const raceEvent = required("RACE_EVENT_ID", uuid);
  if (raceEvent.toLowerCase() === event.toLowerCase()) {
    throw new Error("The one-place race needs a separate event.");
  }
  const price = Number(required("PRICE_MINOR", /^[1-9]\d{0,14}$/));
  const racePrice = Number(required("RACE_PRICE_MINOR", /^(0|[1-9]\d{0,14})$/));
  const opening = Date.parse(required("OPENS_AT", /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/));
  if (
    !Number.isFinite(opening) ||
    opening - Date.now() < 60_000 ||
    opening - Date.now() > 900_000
  ) {
    throw new Error("Schedule the opening between 1 and 15 minutes from now.");
  }
  const availability = async (id) => {
    const response = await api(`/api/events/${id}/availability`);
    if (response.status !== 200 || response.json?.eventId !== id) {
      throw new Error("Could not read the expected event availability.");
    }
    return response.json;
  };
  const before = await availability(event);
  const raceBefore = await availability(raceEvent);
  if (
    before.remainingPlaces !== loadProfile.capacity ||
    Date.parse(before.registrationOpensAt) !== opening ||
    before.registrationState !== "notOpen" ||
    raceBefore.remainingPlaces !== 1 ||
    raceBefore.registrationState !== "open"
  ) {
    throw new Error(
      "Expected a fresh scheduled 800-place event and a separate open one-place event.",
    );
  }
  const evidence = await open(required("EVIDENCE_FILE"), "wx", 0o600);
  try {
    const accounts = await prime(api);
    console.log("Prepared 5,000 distinct verified sessions in memory.");
    await sleep(Math.max(0, opening - 5_000 - Date.now()));
    const { sentAt, ...observedOpening } = await checkOpening(() => availability(event), opening);
    console.log("Registration opening observed; starting the measured load.");
    const book = async (account, eventId, confirmedPriceMinor, places, key, locale) => {
      const participants = [{ name: "Acceptance", email: account.email }];
      if (places === 2) {
        participants.push({
          name: "Acceptance colleague",
          email: `${key}@colleague.acceptance.test`,
        });
      }
      const response = await api("/api/orders", {
        method: "POST",
        headers: {
          Cookie: account.cookie,
          "X-CSRF-Token": account.csrf,
          "Idempotency-Key": key,
        },
        body: { eventId, confirmedPriceMinor, participants, locale },
      });
      if (
        response.status === 201 &&
        (!uuid.test(response.json?.orderId ?? "") ||
          response.json.eventId !== eventId ||
          response.json.state?.status !== (confirmedPriceMinor ? "held" : "confirmed") ||
          response.json.price?.totalMinor !== confirmedPriceMinor * places)
      ) {
        return { status: 201 };
      }
      return response;
    };
    const locale = (i) => (i % 2 ? "en" : "ru");
    const result = await runLoad({
      accounts,
      ...loadProfile,
      startOffsetMs: observedOpening.openMs + performance.now() - sentAt,
      visit: async (_account, i) => requireEventPage(await page(locale(i)), titles[locale(i)]),
      book: (account, places, i) =>
        book(account, event, price, places, `acceptance-load-${i}`, locale(i)),
    });
    const checks = loadAcceptance(result);
    let remainingPlaces = null;
    try {
      ({ remainingPlaces } = await availability(event));
    } catch (error) {
      console.error(`Final availability probe failed: ${error.message}`);
    }
    checks.publicAvailability = remainingPlaces === 0;
    let race = null;
    try {
      race = await raceLastPlace({
        availability: () => availability(raceEvent),
        book: (i, places, key) =>
          book(accounts[i], raceEvent, racePrice, places, `acceptance-race-${i}-${key}`, locale(i)),
      });
    } catch (error) {
      console.error(`Last-place probe failed: ${error.message}`);
    }
    const { rows, accepted, ...summary } = result;
    await evidence.writeFile(
      JSON.stringify({
        event,
        raceEvent,
        prices: { load: price, race: racePrice },
        profile: loadProfile,
        opening: { announced: new Date(opening).toISOString(), ...observedOpening },
        checks,
        remainingPlaces,
        race,
        summary,
        rows,
      }),
    );
    console.log(JSON.stringify({ ...summary, accepted: accepted.length, checks, race: !!race }));
    if (!race || !Object.values(checks).every(Boolean)) process.exitCode = 1;
  } finally {
    await evidence.close();
  }
}

try {
  await main(process.argv[2]);
} catch (error) {
  // Avoid printing parser input, filesystem paths, response bodies, or headers in reports.
  console.error(error.code ? `Acceptance command failed (${error.code}).` : error.message);
  process.exitCode = 1;
}
