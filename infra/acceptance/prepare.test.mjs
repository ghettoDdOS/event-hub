import assert from "node:assert/strict";
import { test } from "node:test";

import { checkEvents, checkTarget, cohort } from "./prepare.mjs";

const project = "eventhub-acceptance-fixture";
const origin = "https://eventhub.fixture.test:18443";
const network = `${project}_product`;
const container = (service, config = {}) => ({
  Config: {
    Labels: {
      "com.docker.compose.project": project,
      "com.docker.compose.service": service,
    },
    Env: config.env ?? [],
  },
  State: { Running: true },
  NetworkSettings: { Networks: { [network]: { IPAddress: config.ip ?? "172.20.0.4" } } },
});
const edge = container("edge", {
  env: [
    "WEB_HOST=eventhub.fixture.test",
    "API_HOST=api.eventhub.fixture.test",
    "CMS_HOST=cms.fixture.test",
    "EDGE_HTTPS_PORT=18443",
  ],
});
edge.NetworkSettings.Ports = { "18443/tcp": [{ HostIp: "127.0.0.1", HostPort: "18443" }] };
const api = container("api", { env: [`WEB_ORIGIN=${origin}`] });
const postgres = container("postgres", { ip: "172.20.0.3" });

test("targets only the confirmed Compose project, loopback HTTPS and same project database", () => {
  assert.equal(checkTarget(project, origin, { edge, api, postgres }), "172.20.0.3");
  assert.throws(() => checkTarget(`${project}-other`, origin, { edge, api, postgres }), /project/i);
  assert.throws(
    () => checkTarget(project, origin.replace("18443", "18444"), { edge, api, postgres }),
    /target/i,
  );
  assert.throws(
    () =>
      checkTarget(project, origin, {
        edge: {
          ...edge,
          NetworkSettings: { Ports: { "18443/tcp": [{ HostIp: "0.0.0.0", HostPort: "18443" }] } },
        },
        api,
        postgres,
      }),
    /target/i,
  );
  assert.throws(
    () =>
      checkTarget(project, origin, {
        edge: {
          ...edge,
          NetworkSettings: { Ports: { "8443/tcp": [{ HostIp: "127.0.0.1", HostPort: "18443" }] } },
        },
        api,
        postgres,
      }),
    /target/i,
  );
  assert.throws(
    () =>
      checkTarget(project, origin, {
        edge,
        api,
        postgres: { ...postgres, NetworkSettings: { Networks: {} } },
      }),
    /database/i,
  );
});

const now = Date.parse("2030-01-01T10:00:00Z");
const load = { id: "load", capacity: 800, opensAt: "2030-01-01T10:10:00Z", priceMinor: 19900 };
const race = { id: "race", capacity: 1, opensAt: "2030-01-01T09:00:00Z", priceMinor: 0 };
const row = (event) => ({
  ...event,
  generation: 3,
  orders: 0,
  registrations: 0,
  periods: 0,
  occupied: 0,
  status: "published",
  startsAt: "2030-01-01T11:00:00Z",
});

test("rejects prior orders or registration history even when all seats are available", () => {
  assert.doesNotThrow(() => checkEvents([load, race], [row(load), row(race)], now));
  for (const field of ["orders", "registrations", "periods", "occupied"]) {
    assert.throws(
      () => checkEvents([load, race], [row(load), { ...row(race), [field]: 1 }], now),
      /not empty/i,
    );
  }
});

test("rejects wrong CMS terms or an event closing before the end of the run", () => {
  assert.throws(
    () => checkEvents([load, race], [{ ...row(load), priceMinor: 1 }, row(race)], now),
    /terms/i,
  );
  assert.throws(
    () =>
      checkEvents(
        [load, race],
        [{ ...row(load), startsAt: "2030-01-01T10:28:00Z" }, row(race)],
        now,
      ),
    /window/i,
  );
});

test("builds exactly 5,000 distinct login addresses in a synthetic window namespace", () => {
  const rows = cohort("healthy-01", "synthetic-secret");
  assert.equal(rows.length, 5000);
  assert.equal(new Set(rows.map(({ email }) => email)).size, 5000);
  assert.ok(
    rows.every(
      ({ email, password }) =>
        email.endsWith("@healthy-01.load.acceptance.test") && password === "synthetic-secret",
    ),
  );
});
