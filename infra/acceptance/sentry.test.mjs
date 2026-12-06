import assert from "node:assert/strict";
import { test } from "node:test";
import { gzipSync } from "node:zlib";

import { startReceiver } from "./sentry.mjs";

const browser = "http://127.0.0.1:3100";
const envelope = (value) =>
  `${JSON.stringify({ event_id: "a".repeat(32) })}\n${JSON.stringify({ type: "event" })}\n${JSON.stringify({ exception: { values: [{ value }] }, extra: { private: "not-an-artifact" } })}`;

test("counts only designated synthetic browser and server errors without exposing bodies", async () => {
  const receiver = await startReceiver(browser);
  try {
    const send = (id, body, headers = {}) =>
      fetch(`${receiver.origin}/api/${id}/envelope/`, { method: "POST", body, headers });
    const accepted = await send(1, envelope("eventhub-acceptance-browser"), { Origin: browser });
    assert.equal(accepted.status, 200);
    assert.equal(accepted.headers.get("access-control-allow-origin"), browser);
    assert.equal(
      (
        await send(2, gzipSync(envelope("eventhub-acceptance-server")), {
          "Content-Encoding": "gzip",
        })
      ).status,
      200,
    );
    assert.equal((await send(2, envelope("anything else"))).status, 422);
    assert.equal(
      (await send(2, envelope("eventhub-acceptance-server"), { Origin: browser })).status,
      403,
    );
    assert.equal(
      (await send(1, envelope("eventhub-acceptance-browser"), { Origin: "https://external.test" }))
        .status,
      403,
    );
    const summary = await (await fetch(`${receiver.origin}/summary`)).json();
    assert.deepEqual(summary, { browser: 1, server: 1, rejected: 3 });
  } finally {
    await receiver.close();
  }
});

test("rejects non-loopback Web origin and envelopes outside the bounded fixture format", async () => {
  await assert.rejects(startReceiver("https://shared.example.test"), /loopback/);
  const receiver = await startReceiver(browser);
  try {
    const url = `${receiver.origin}/api/1/envelope/`;
    const send = (body, extra = {}) =>
      fetch(url, { method: "POST", body, headers: { Origin: browser, ...extra } });
    assert.equal((await send("not an envelope")).status, 422);
    assert.equal((await send(envelope("eventhub-acceptance-browser") + "\n{}")).status, 422);
    assert.equal(
      (await send(gzipSync(Buffer.alloc(300_000)), { "Content-Encoding": "gzip" })).status,
      413,
    );
    assert.equal((await send(Buffer.alloc(300_000))).status, 413);
  } finally {
    await receiver.close();
  }
});
