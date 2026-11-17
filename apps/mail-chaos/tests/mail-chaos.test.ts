import assert from "node:assert/strict";

import { test } from "vitest";

import { request, sleep, startEnvironment, until } from "../../../packages/test-support/helpers.ts";

test(
  "controller restores slow after proxy restart without re-enabling a disabled proxy",
  { timeout: 90_000 },
  async (t) => {
    const env = await startEnvironment(t.onTestFinished);
    const proxy = async () => (await request(env.urls.toxiproxy, "/proxies/smtp")).body;
    try {
      await env.recreate("mail-chaos", {
        MAIL_SLOW_RATE: "1",
        MAIL_SLOW_LATENCY_MS: "150",
        MAIL_SLOW_JITTER_MS: "0",
        MAIL_OUTAGE_RATE: "0",
      });
      await until(async () =>
        (await proxy()).toxics.some(
          (toxic: { name: string; toxicity: number }) =>
            toxic.name === "slow" && toxic.toxicity === 1,
        ),
      );
      env.compose("restart", "toxiproxy");
      env.refresh();
      await until(async () => (await request(env.urls.toxiproxy, "/version")).status === 200);
      await until(
        async () => (await proxy()).toxics.some((toxic: { name: string }) => toxic.name === "slow"),
        {
          timeout: 16_000,
          label: "10-second slow reconciliation",
        },
      );
      assert.ok(
        env.compose("logs", "--no-color", "mail-chaos").includes('"event":"slow_restored"'),
      );
      assert.equal(
        (
          await request(env.urls.toxiproxy, "/proxies/smtp", {
            method: "POST",
            body: { enabled: false },
          })
        ).status,
        200,
      );
      await sleep(11_000);
      assert.equal((await proxy()).enabled, false);
    } finally {
      await env.calm();
    }
  },
);
