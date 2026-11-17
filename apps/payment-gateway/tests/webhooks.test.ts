import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
import { createServer } from "node:http";
import type { IncomingHttpHeaders } from "node:http";

import { afterAll, beforeAll, describe, test } from "vitest";

import {
  id,
  payment,
  request,
  sleep,
  startEnvironment,
  until,
} from "../../../packages/test-support/helpers.ts";

type ReceivedWebhook = { raw: string; headers: IncomingHttpHeaders };
type RecordedWebhook = ReceivedWebhook & { receivedAt: number };

describe(
  "signed webhooks retry and duplicate without changing event identity",
  { timeout: 180_000 },
  () => {
    let env: Awaited<ReturnType<typeof startEnvironment>>;
    let receiver: string;
    let cleanup: (() => Promise<void>) | undefined;
    beforeAll(async () => {
      env = await startEnvironment((fn) => (cleanup = fn));
      receiver = env.fixture("webhook-receiver.mts", { alias: "webhook", port: 9090 });
      await until(async () => (await request(receiver, "/health")).status === 200);
    });
    afterAll(() => cleanup?.());
    const records = async (): Promise<RecordedWebhook[]> =>
      (await request(receiver, "/records")).body;
    const configure = async (body: { statuses?: number[]; fallback?: number }) => {
      assert.equal((await request(receiver, "/control", { method: "PUT", body })).status, 200);
    };
    const emit = async () => {
      const created = await env.gateway("/v1/payments", {
        method: "POST",
        body: payment({ notification_url: "http://webhook:9090/events" }),
        headers: { "Idempotency-Key": id() },
      });
      assert.equal(created.status, 200);
      assert.equal(
        (await env.gateway(`/v1/test/payments/${created.body.id}/succeed`, { method: "POST" }))
          .status,
        200,
      );
      return created.body.id;
    };
    const verify = (entries: ReceivedWebhook[], paymentId: string) => {
      const events = entries.map(({ raw, headers }) => {
        const event = JSON.parse(raw);
        assert.equal(headers["x-gateway-event-id"], event.id);
        assert.equal(
          headers["x-gateway-signature"],
          "sha256=" + createHmac("sha256", "test_secret_change_me").update(raw).digest("hex"),
        );
        assert.equal(event.event, "payment.succeeded");
        assert.equal(event.type, "notification");
        assert.equal(event.object.id, paymentId);
        assert.equal(event.object.status, "succeeded");
        return event;
      });
      assert.equal(new Set(events.map((e) => e.id)).size, 1);
      assert.equal(new Set(entries.map((e) => e.raw)).size, 1);
      return events[0].id;
    };
    test("host callback address is reachable from the gateway container", async () => {
      const host = env.compose(
        "exec",
        "-T",
        "payment-gateway",
        "node",
        "-e",
        'require("node:dns").lookup("host.docker.internal",(e,a)=>{if(e)throw e;console.log(a)})',
      );
      let received: ReceivedWebhook | undefined;
      const server = createServer(async (req, res) => {
        const chunks = [];
        for await (const chunk of req) chunks.push(chunk);
        received = { raw: Buffer.concat(chunks).toString("utf8"), headers: req.headers };
        res.writeHead(204).end();
      });
      try {
        await new Promise<void>((resolve, reject) => {
          server.once("error", reject);
          server.listen(Number(process.env.EVENTHUB_TEST_HOST_WEBHOOK_PORT ?? 0), host, resolve);
        });
        const address = server.address();
        assert.ok(address && typeof address !== "string");
        const created = await env.gateway("/v1/payments", {
          method: "POST",
          body: payment({
            notification_url: `http://host.docker.internal:${address.port}/events`,
          }),
          headers: { "Idempotency-Key": id() },
        });
        assert.equal(created.status, 200);
        await env.gateway(`/v1/test/payments/${created.body.id}/succeed`, { method: "POST" });
        const entry = await until(() => received, {
          label: `host webhook at ${host}:${address.port}; check the host firewall`,
        });
        assert.ok(entry);
        verify([entry], created.body.id);
      } finally {
        server.closeAllConnections();
        await new Promise<void>((resolve, reject) =>
          server.close((error) => (error ? reject(error) : resolve())),
        );
      }
    });
    test("500 responses back off by 5, 10 and 20 seconds, then 2xx stops the chain", async () => {
      await configure({ statuses: [500, 500, 500, 204] });
      await env.withChaos("gateway", { webhook_max_attempts: 5 }, async () => {
        const paymentId = await emit();
        const entries = await until(
          async () => {
            const list = await records();
            return list.length === 4 ? list : undefined;
          },
          { timeout: 45_000, label: "four delivery attempts" },
        );
        assert.ok(entries);
        const eventId = verify(entries, paymentId);
        for (const [index, lower, upper] of [
          [1, 4_800, 8_000],
          [2, 9_800, 13_000],
          [3, 19_800, 24_000],
        ]) {
          const elapsed = entries[index].receivedAt - entries[index - 1].receivedAt;
          assert.ok(elapsed >= lower && elapsed <= upper, `retry ${index}: ${elapsed}ms`);
        }
        await until(
          async () =>
            (await request(env.urls.gateway, "/_admin/deliveries")).body.filter(
              (d: { event_id: string }) => d.event_id === eventId,
            ).length === 4,
        );
        const state = (await request(env.urls.gateway, "/_admin/state")).body;
        assert.equal(
          (Object.values(state.outbox) as { event: { id: string } }[]).filter(
            (job) => job.event.id === eventId,
          ).length,
          0,
        );
        await sleep(1_000);
        assert.equal((await records()).length, 4);
      });
    });
    test("the configured attempt limit leaves no pending retry", async () => {
      await configure({ fallback: 503 });
      await env.withChaos("gateway", { webhook_max_attempts: 2 }, async () => {
        const paymentId = await emit();
        const entries = await until(
          async () => {
            const list = await records();
            return list.length === 2 ? list : undefined;
          },
          { timeout: 10_000 },
        );
        assert.ok(entries);
        const eventId = verify(entries, paymentId);
        await until(
          async () =>
            (await request(env.urls.gateway, "/_admin/deliveries")).body.filter(
              (d: { event_id: string }) => d.event_id === eventId,
            ).length === 2,
        );
        assert.equal(
          (
            Object.values((await request(env.urls.gateway, "/_admin/state")).body.outbox) as {
              event: { id: string };
            }[]
          ).filter((j) => j.event.id === eventId).length,
          0,
        );
      });
    });
    test("forced duplicate delivery retains raw body and HMAC", async () => {
      await configure({});
      await env.withChaos(
        "gateway",
        { webhook_duplicate_rate: 1, webhook_late_max_seconds: 1 },
        async () => {
          const paymentId = await emit();
          const entries = await until(
            async () => {
              const list = await records();
              return list.length === 2 ? list : undefined;
            },
            { timeout: 8_000 },
          );
          assert.ok(entries);
          verify(entries, paymentId);
        },
      );
    });
  },
);
