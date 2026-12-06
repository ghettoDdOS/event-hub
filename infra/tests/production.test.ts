import assert from "node:assert/strict";
import { once } from "node:events";
import { createServer } from "node:net";

import { test } from "vitest";

import { amount, id, payment, startEnvironment } from "../../packages/test-support/helpers.ts";
import { smtpFromContainer } from "../../packages/test-support/smtp.ts";

test(
  "explicit production override runs dependencies with writable data volumes and private ports",
  { timeout: 120_000 },
  async (t) => {
    const occupied = createServer().listen(0, "127.0.0.1");
    t.onTestFinished(() => new Promise<void>((done) => occupied.close(() => done())));
    await once(occupied, "listening");
    const address = occupied.address();
    assert.ok(address && typeof address !== "string");
    const previousPort = process.env.MAILPIT_UI_PORT;
    let env: Awaited<ReturnType<typeof startEnvironment>>;
    try {
      process.env.MAILPIT_UI_PORT = String(address.port);
      env = await startEnvironment(t.onTestFinished, {}, { production: true });
    } finally {
      if (previousPort === undefined) delete process.env.MAILPIT_UI_PORT;
      else process.env.MAILPIT_UI_PORT = previousPort;
    }
    assert.notEqual(new URL(env.urls.mailpit).port, String(address.port));
    for (const name of ["payment-gateway", "partner-api", "mailpit", "toxiproxy", "mail-chaos"]) {
      const container: {
        HostConfig: { ReadonlyRootfs: boolean };
        NetworkSettings: { Ports: Record<string, { HostIp: string }[] | null> };
      } = JSON.parse(env.docker("inspect", env.compose("ps", "-aq", name)))[0];
      assert.equal(container.HostConfig.ReadonlyRootfs, true, name);
      for (const ports of Object.values(container.NetworkSettings.Ports)) {
        for (const port of ports ?? []) assert.equal(port.HostIp, "127.0.0.1");
      }
    }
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
    assert.equal(
      (
        await env.gateway("/v1/refunds", {
          method: "POST",
          body: { payment_id: created.body.id, amount: amount("10.00") },
          headers: { "Idempotency-Key": id() },
        })
      ).status,
      200,
    );
    assert.equal(smtpFromContainer(env).accepted, true);
  },
);
