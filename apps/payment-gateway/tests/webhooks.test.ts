import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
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
    test("container callback receives and acknowledges a signed event", async () => {
      await configure({});
      const paymentId = await emit();
      const entries = await until(async () => {
        const list = await records();
        return list.length === 1 ? list : undefined;
      });
      assert.ok(entries);
      const eventId = verify(entries, paymentId);
      const delivery = await until(async () =>
        (await request(env.urls.gateway, "/_admin/deliveries")).body.find(
          (entry: { event_id: string }) => entry.event_id === eventId,
        ),
      );
      assert.equal(delivery.url, "http://webhook:9090/events");
      assert.equal(delivery.status, 204);
      assert.equal(delivery.ok, true);
      assert.equal(delivery.attempt, 1);
      const state = (await request(env.urls.gateway, "/_admin/state")).body;
      assert.equal(
        (Object.values(state.outbox) as { event: { id: string } }[]).filter(
          (job) => job.event.id === eventId,
        ).length,
        0,
      );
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
