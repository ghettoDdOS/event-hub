import assert from "node:assert/strict";

import { afterAll, beforeAll, describe, test } from "vitest";

import { sendMail } from "../../packages/test-support/fixtures/smtp-client.mts";
import { id, request, startEnvironment, until } from "../../packages/test-support/helpers.ts";
import { smtpFromContainer } from "../../packages/test-support/smtp.ts";
describe(
  "SMTP proxy delivers mail, injects delay and recovers after outages",
  { timeout: 180_000 },
  () => {
    let env: Awaited<ReturnType<typeof startEnvironment>>;
    let cleanup: (() => Promise<void>) | undefined;
    beforeAll(async () => {
      env = await startEnvironment((fn) => (cleanup = fn));
    });
    afterAll(() => cleanup?.());
    const proxy = async () => (await request(env.urls.toxiproxy, "/proxies/smtp")).body;
    const toggle = async (enabled: boolean) =>
      assert.equal(
        (await request(env.urls.toxiproxy, "/proxies/smtp", { method: "POST", body: { enabled } }))
          .status,
        200,
      );
    test("container delivery uses the smtp alias and is captured in Mailpit", async () => {
      const marker = id();
      assert.deepEqual(smtpFromContainer(env, marker), { accepted: true, marker });
      await until(async () =>
        (await request(env.urls.mailpit, "/api/v1/messages")).body.messages.some(
          (message: { Subject: string }) => message.Subject === marker,
        ),
      );
    });
    test("forced latency and outage are observable, then delivery resumes", async () => {
      const saved = await proxy();
      const marker = id();
      try {
        assert.equal(
          (
            await request(env.urls.toxiproxy, "/proxies/smtp/toxics", {
              method: "POST",
              body: {
                name: "slow",
                type: "latency",
                stream: "downstream",
                toxicity: 1,
                attributes: { latency: 150, jitter: 0 },
              },
            })
          ).status,
          200,
        );
        const started = Date.now();
        assert.equal(smtpFromContainer(env, marker).accepted, true);
        assert.ok(Date.now() - started >= 900);
        await toggle(false);
        assert.throws(() => smtpFromContainer(env, id()));
        const [host, port] = env.compose("port", "toxiproxy", "1025").split(":");
        await assert.rejects(sendMail({ host, port: Number(port), marker: id(), timeout: 2_000 }));
        await toggle(true);
        assert.equal(smtpFromContainer(env).accepted, true);
      } finally {
        await request(env.urls.toxiproxy, "/proxies/smtp/toxics/slow", { method: "DELETE" });
        await toggle(saved.enabled);
      }
    });
  },
);
