import assert from "node:assert/strict";

import {
  amount,
  id,
  payment,
  request,
  startEnvironment,
  ticket,
  until,
} from "../packages/test-support/helpers.ts";
import type { Cleanup } from "../packages/test-support/helpers.ts";
import { smtpFromContainer } from "../packages/test-support/smtp.ts";

const cleanup: Cleanup[] = [];
try {
  const env = await startEnvironment((fn) => cleanup.push(fn));
  const result = await env.gateway("/v1/payments", {
    method: "POST",
    body: payment(),
    headers: { "Idempotency-Key": id() },
  });
  assert.equal(result.status, 200);
  const paid = await env.gateway(`/v1/test/payments/${result.body.id}/succeed`, { method: "POST" });
  assert.equal(paid.body.status, "succeeded");
  const refunded = await env.gateway("/v1/refunds", {
    method: "POST",
    body: { payment_id: result.body.id, amount: amount("10.00") },
    headers: { "Idempotency-Key": id() },
  });
  assert.equal(refunded.status, 200);
  assert.equal(
    (await env.partner("/api/v1/tickets", { method: "POST", body: ticket() })).status,
    201,
  );
  const marker = id();
  assert.equal(smtpFromContainer(env, marker).accepted, true);
  await until(async () =>
    (await request(env.urls.mailpit, "/api/v1/messages")).body.messages.some(
      (m: { Subject: string }) => m.Subject === marker,
    ),
  );
  console.log(
    JSON.stringify({
      status: "ok",
      project: env.project,
      payment: result.body.id,
      refund: refunded.body.id,
      mail: marker,
    }),
  );
} finally {
  for (const fn of cleanup.reverse()) await fn();
}
