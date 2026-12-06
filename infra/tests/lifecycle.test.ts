import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { appendFile, mkdir, readFile, unlink, writeFile } from "node:fs/promises";

import { afterAll, beforeAll, describe, test } from "vitest";

import {
  amount,
  id,
  payment,
  request,
  startEnvironment,
  ticket,
  until,
} from "../../packages/test-support/helpers.ts";
import { smtpFromContainer } from "../../packages/test-support/smtp.ts";

describe(
  "graceful lifecycle preserves volumes, pending callbacks and operator configuration",
  { timeout: 240_000 },
  () => {
    let env: Awaited<ReturnType<typeof startEnvironment>>;
    let cleanup: (() => Promise<void>) | undefined;
    beforeAll(async () => {
      env = await startEnvironment((fn) => (cleanup = fn));
    });
    afterAll(() => cleanup?.());
    const assertIsolatedCallbacks = () => {
      const target = env.compose(
        "exec",
        "-T",
        "payment-gateway",
        "printenv",
        "GATEWAY_WEBHOOK_URL",
      );
      assert.equal(new URL(target).hostname, "127.0.0.1");
      if (process.env.EVENTHUB_TEST_SUBNET) {
        const [network] = JSON.parse(env.docker("network", "inspect", `${env.project}_default`));
        assert.deepEqual(
          network.IPAM.Config.map((pool: { Subnet: string }) => pool.Subnet),
          [process.env.EVENTHUB_TEST_SUBNET],
        );
      }
    };
    test("fallback callbacks stay inside the test gateway container", async () => {
      assertIsolatedCallbacks();
      const created = await env.gateway("/v1/payments", {
        method: "POST",
        body: payment(),
        headers: { "Idempotency-Key": id() },
      });
      assert.equal(created.status, 200);
      assert.equal(
        (await env.gateway(`/v1/test/payments/${created.body.id}/succeed`, { method: "POST" }))
          .status,
        200,
      );
      const delivery = await until(async () =>
        (await request(env.urls.gateway, "/_admin/deliveries")).body.find(
          (entry: { object_id: string }) => entry.object_id === created.body.id,
        ),
      );
      assert.equal(new URL(delivery.url).hostname, "127.0.0.1");
    });
    const key = id();
    const body = payment({ notification_url: "http://webhook:9090/events" });
    const refundBody: { amount: ReturnType<typeof amount>; payment_id?: string } = {
      amount: amount("10.00"),
    };
    const refundKey = id();
    let p: { id: string };
    let issued: { ticket_id: string };
    const marker = id();
    test("graceful restart resumes a saved callback and keeps IDs, refunds, tickets and mail", async () => {
      const receiver = env.fixture("webhook-receiver.mts", { alias: "webhook", port: 9090 });
      await until(async () => (await request(receiver, "/health")).status === 200);
      await request(receiver, "/control", { method: "PUT", body: { fallback: 503 } });
      await env.chaos("gateway", { webhook_max_attempts: 8 });
      p = (
        await env.gateway("/v1/payments", {
          method: "POST",
          body,
          headers: { "Idempotency-Key": key },
        })
      ).body;
      assert.equal(
        (await env.gateway(`/v1/test/payments/${p.id}/succeed`, { method: "POST" })).status,
        200,
      );
      refundBody.payment_id = p.id;
      const refunded = await env.gateway("/v1/refunds", {
        method: "POST",
        body: refundBody,
        headers: { "Idempotency-Key": refundKey },
      });
      assert.equal(refunded.status, 200);
      issued = (await env.partner("/api/v1/tickets", { method: "POST", body: ticket() })).body;
      assert.equal(smtpFromContainer(env, marker).accepted, true);
      await until(
        async () => (await request(env.urls.gateway, "/_admin/deliveries")).body.length >= 2,
      );
      assert.ok(
        Object.keys((await request(env.urls.gateway, "/_admin/state")).body.outbox).length >= 2,
      );
      env.compose("stop", "payment-gateway", "partner-api", "mailpit");
      await request(receiver, "/control", { method: "PUT", body: {} });
      env.compose("start", "mailpit", "partner-api", "payment-gateway");
      env.refresh();
      await until(async () => (await request(env.urls.gateway, "/health")).status === 200);
      await env.calm();
      assert.equal((await env.gateway(`/v1/payments/${p.id}`)).body.status, "succeeded");
      assert.deepEqual(
        (await env.gateway(`/v1/payments/${p.id}`)).body.refunded_amount,
        amount("10.00"),
      );
      assert.equal(
        (
          await env.gateway("/v1/payments", {
            method: "POST",
            body,
            headers: { "Idempotency-Key": key },
          })
        ).body.id,
        p.id,
      );
      assert.equal(
        (
          await env.gateway("/v1/refunds", {
            method: "POST",
            body: refundBody,
            headers: { "Idempotency-Key": refundKey },
          })
        ).body.id,
        refunded.body.id,
      );
      assert.deepEqual((await env.partner(`/api/v1/tickets/${issued.ticket_id}`)).body, issued);
      await until(async () =>
        (await request(env.urls.mailpit, "/api/v1/messages")).body.messages.some(
          (m: { Subject: string }) => m.Subject === marker,
        ),
      );
      await until(
        async () => {
          const records: { raw: string }[] = (await request(receiver, "/records")).body;
          return (
            records.some((r) => JSON.parse(r.raw).object.id === p.id) &&
            records.some((r) => JSON.parse(r.raw).object.id === refunded.body.id)
          );
        },
        { timeout: 15_000, label: "restored callbacks" },
      );
      await until(
        async () =>
          Object.keys((await request(env.urls.gateway, "/_admin/state")).body.outbox).length === 0,
      );
      env.clearFixtures();
    });
    test("make up creates only a missing configuration and down/up retains all data", async () => {
      await unlink(env.envFile);
      env.make("up");
      assertIsolatedCallbacks();
      env.refresh();
      await appendFile(
        env.envFile,
        "\n# preserved operator settings\nGATEWAY_PUBLIC_URL=http://localhost:18081\n",
      );
      const hash = async () =>
        createHash("sha256")
          .update(await readFile(env.envFile))
          .digest("hex");
      const before = await hash();
      env.make("up");
      assertIsolatedCallbacks();
      assert.equal(await hash(), before);
      env.refresh();
      env.make("down");
      env.make("up");
      assertIsolatedCallbacks();
      env.refresh();
      await env.calm();
      assert.equal(await hash(), before);
      assert.equal((await env.gateway(`/v1/payments/${p.id}`)).body.status, "succeeded");
      assert.equal(
        (await env.partner(`/api/v1/tickets/${issued.ticket_id}`)).body.status,
        "issued",
      );
      assert.ok(
        (await request(env.urls.mailpit, "/api/v1/messages")).body.messages.some(
          (m: { Subject: string }) => m.Subject === marker,
        ),
      );
    });
    test("make profiles and admin reset separate faults from data", async () => {
      env.make("chaos-default");
      assert.equal((await request(env.urls.gateway, "/_admin/chaos")).body.error_rate, 0.01);
      assert.equal((await request(env.urls.partner, "/_admin/chaos")).body.duplicate_rate, 0.3);
      await until(async () =>
        (await request(env.urls.toxiproxy, "/proxies/smtp")).body.toxics.some(
          (toxic: { name: string }) => toxic.name === "slow",
        ),
      );
      env.make("calm");
      assert.equal((await request(env.urls.gateway, "/_admin/chaos")).body.error_rate, 0);
      assert.deepEqual((await request(env.urls.toxiproxy, "/proxies/smtp")).body.toxics, []);
      assert.equal((await request(env.urls.toxiproxy, "/proxies/smtp")).body.enabled, true);
      assert.throws(() => env.fixture("missing-file.mjs", { alias: "failure" }));
      env.clearFixtures();
      assert.equal(smtpFromContainer(env).accepted, true);
      await env.chaos("gateway", { error_rate: 1 });
      assert.equal(
        (await request(env.urls.gateway, "/_admin/reset", { method: "POST" })).body.status,
        "reset",
      );
      assert.equal((await request(env.urls.gateway, "/_admin/chaos")).body.error_rate, 1);
      await request(env.urls.gateway, "/_admin/chaos/reset", { method: "POST" });
      assert.equal((await request(env.urls.gateway, "/_admin/chaos")).body.error_rate, 0.01);
      assert.equal((await request(env.urls.gateway, "/_admin/summary")).body.payments_total, 0);
      env.make("reset");
      env.make("up");
      assertIsolatedCallbacks();
      env.refresh();
      assert.equal((await request(env.urls.partner, "/_admin/summary")).body.tickets_total, 0);
      assert.equal((await request(env.urls.mailpit, "/api/v1/messages")).body.total, 0);
    });
    test("an answering process with failing readiness makes startup fail", async () => {
      const original = await readFile(env.configFile, "utf8");
      const config = JSON.parse(original);
      config.services.mailpit.healthcheck = {
        test: ["CMD", "/bin/false"],
        interval: "1s",
        timeout: "1s",
        retries: 1,
      };
      try {
        await writeFile(env.configFile, JSON.stringify(config));
        assert.throws(
          () => env.compose("up", "-d", "--wait", "--wait-timeout", "5", "mailpit"),
          (error) =>
            error instanceof Error &&
            "stderr" in error &&
            /unhealthy|not healthy|timeout/i.test(String(error.stderr)),
        );
      } finally {
        await writeFile(env.configFile, original);
        env.compose("up", "-d", "--wait", "mailpit");
        env.refresh();
        await env.calm();
      }
    });
    test("teardown removes its resources even after temporary configuration disappears", async () => {
      const originalEnv = await readFile(env.envFile, "utf8");
      const originalConfig = await readFile(env.configFile, "utf8");
      try {
        await unlink(env.envFile);
        await unlink(env.configFile);
        assert.ok(cleanup);
        await cleanup();
        cleanup = undefined;
        for (const args of [
          ["ps", "-aq"],
          ["network", "ls", "-q"],
          ["volume", "ls", "-q"],
        ]) {
          assert.equal(
            env.docker(...args, "--filter", `label=com.docker.compose.project=${env.project}`),
            "",
          );
        }
      } finally {
        if (cleanup) {
          await mkdir(env.directory, { recursive: true });
          await writeFile(env.envFile, originalEnv);
          await writeFile(env.configFile, originalConfig);
        }
      }
    });
  },
);
