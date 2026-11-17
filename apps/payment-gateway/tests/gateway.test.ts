import assert from "node:assert/strict";
import { readFile, writeFile } from "node:fs/promises";

import { afterAll, beforeAll, describe, test } from "vitest";

import {
  amount,
  id,
  payment,
  request,
  sleep,
  startEnvironment,
} from "../../../packages/test-support/helpers.ts";

describe(
  "gateway preserves successful, concurrent and ambiguous operation contracts",
  { timeout: 180_000 },
  () => {
    let env: Awaited<ReturnType<typeof startEnvironment>>;
    let cleanup: (() => Promise<void>) | undefined;
    beforeAll(async () => {
      env = await startEnvironment((fn) => (cleanup = fn));
    });
    afterAll(() => cleanup?.());
    const create = (
      body: unknown = payment(),
      key = id(),
      options: NonNullable<Parameters<typeof request>[2]> = {},
    ) =>
      env.gateway("/v1/payments", {
        method: "POST",
        body,
        headers: { "Idempotency-Key": key },
        ...options,
      });
    const refund = (
      body: unknown,
      key = id(),
      options: NonNullable<Parameters<typeof request>[2]> = {},
    ) =>
      env.gateway("/v1/refunds", {
        method: "POST",
        body,
        headers: { "Idempotency-Key": key },
        ...options,
      });
    const pay = async (p: { id: string }) => {
      const result = await env.gateway(`/v1/test/payments/${p.id}/succeed`, { method: "POST" });
      assert.equal(result.status, 200);
      assert.equal(result.body.status, "succeeded");
    };
    test("authentication, raw input and validation errors retain their status", async () => {
      assert.equal(
        (await request(env.urls.gateway, "/v1/payments", { method: "POST", body: payment() })).body
          .error,
        "unauthorized",
      );
      assert.equal(
        (await env.gateway("/v1/payments", { method: "POST", body: payment() })).body.error,
        "idempotency_key_required",
      );
      for (const body of [
        {},
        { amount: amount("0.00") },
        { amount: { value: "1.00", currency: "USD" } },
        payment({ metadata: [] }),
        payment({ notification_url: "file:/tmp/test" }),
      ]) {
        const result = await create(body);
        assert.equal(result.status, 400);
        assert.equal(result.body.error, "invalid_request");
      }
      assert.equal((await create(payment(), id(), { raw: "[]" })).body.error, "invalid_json");
      assert.equal((await env.gateway("/v1/payments/missing")).status, 404);
      const supplementary = "\u{1D11E}";
      const accepted = await create(payment({ description: supplementary.repeat(64) }));
      assert.equal(accepted.status, 200);
      assert.equal(accepted.body.description, supplementary.repeat(64));
      const rejected = await create(payment({ description: supplementary.repeat(65) }));
      assert.equal(rejected.status, 400);
      assert.equal(rejected.body.error, "invalid_request");
    });
    test("create, form actions, redirect and test actions require no action idempotency key", async () => {
      const created = await create(payment({ return_url: "http://example.test/return" }));
      assert.equal(created.status, 200);
      assert.equal(created.body.status, "pending");
      assert.equal(created.body.paid, false);
      assert.deepEqual(created.body.amount, amount());
      assert.deepEqual(created.body.refunded_amount, amount("0.00"));
      assert.equal(
        Date.parse(created.body.expires_at) - Date.parse(created.body.created_at),
        60 * 60_000,
      );
      assert.equal(
        created.body.confirmation.confirmation_url,
        `http://localhost:8081/pay/${created.body.id}`,
      );
      assert.deepEqual((await env.gateway(`/v1/payments/${created.body.id}`)).body, created.body);
      const page = await request(env.urls.gateway, `/pay/${created.body.id}`);
      assert.equal(page.status, 200);
      assert.ok(page.body.includes(`/pay/${created.body.id}/confirm`));
      const confirmed = await request(env.urls.gateway, `/pay/${created.body.id}/confirm`, {
        method: "POST",
        raw: "",
      });
      assert.equal(confirmed.status, 303);
      assert.equal(confirmed.headers.get("location"), "http://example.test/return");
      assert.equal((await env.gateway(`/v1/payments/${created.body.id}`)).body.status, "succeeded");
      const declined = (await create()).body;
      assert.equal(
        (await request(env.urls.gateway, `/pay/${declined.id}/decline`, { method: "POST" })).status,
        200,
      );
      assert.equal(
        (await env.gateway(`/v1/payments/${declined.id}`)).body.cancellation_details.reason,
        "canceled_by_payer",
      );
      const canceled = (await create()).body;
      assert.equal(
        (await env.gateway(`/v1/test/payments/${canceled.id}/cancel`, { method: "POST" })).body
          .status,
        "canceled",
      );
      const paid = (await create()).body;
      await pay(paid);
      assert.equal(
        (await env.gateway(`/v1/test/payments/${paid.id}/succeed`, { method: "POST" })).status,
        409,
      );
    });
    test("concurrent payment keys yield one effect and a raw-body mismatch yields 409", async () => {
      const before = (await request(env.urls.gateway, "/_admin/summary")).body.payments_total;
      const body = payment();
      const key = id();
      const responses = await Promise.all(Array.from({ length: 8 }, () => create(body, key)));
      assert.ok(responses.every((r) => r.status === 200 && r.body.id === responses[0].body.id));
      assert.deepEqual((await create(body, key)).body, responses[0].body);
      for (const raw of [
        JSON.stringify(body, null, 2),
        JSON.stringify({ ...body, description: "changed" }),
      ]) {
        const conflict = await create(body, key, { raw });
        assert.equal(conflict.status, 409);
        assert.equal(conflict.body.error, "idempotency_key_reused");
      }
      const state = (await request(env.urls.gateway, "/_admin/state")).body;
      assert.equal(Object.keys(state.payments).length, before + 1);
      const summary = (await request(env.urls.gateway, "/_admin/summary")).body;
      assert.equal(summary.payments_total, before + 1);
      assert.deepEqual(summary.multiple_charges, []);
    });
    test("refund idempotency and competing refunds cannot exceed the balance", async () => {
      const p = (await create()).body;
      assert.equal(
        (await refund({ payment_id: p.id, amount: amount("10.00") })).body.error,
        "invalid_status",
      );
      await pay(p);
      const body = { payment_id: p.id, amount: amount("30.00") };
      const key = id();
      const results = await Promise.all(Array.from({ length: 8 }, () => refund(body, key)));
      assert.ok(results.every((r) => r.status === 200 && r.body.id === results[0].body.id));
      assert.deepEqual((await refund(body, key)).body, results[0].body);
      assert.equal(
        (await env.gateway(`/v1/refunds/${results[0].body.id}`)).body.id,
        results[0].body.id,
      );
      const conflict = await refund(body, key, { raw: JSON.stringify(body, null, 2) });
      assert.equal(conflict.status, 409);
      assert.equal(conflict.body.error, "idempotency_key_reused");
      const competing = await Promise.all([
        refund({ payment_id: p.id, amount: amount("50.00") }),
        refund({ payment_id: p.id, amount: amount("50.00") }),
      ]);
      assert.deepEqual(competing.map((r) => r.status).sort(), [200, 409]);
      const rejected = competing.find((r) => r.status === 409);
      assert.ok(rejected);
      assert.equal(rejected.body.error, "refund_exceeds_payment");
      assert.deepEqual(
        (await env.gateway(`/v1/payments/${p.id}`)).body.refunded_amount,
        amount("80.00"),
      );
      const state = (await request(env.urls.gateway, "/_admin/state")).body;
      const refunds: { payment_id: string }[] = Object.values(state.refunds);
      assert.equal(refunds.filter((r) => r.payment_id === p.id).length, 2);
      assert.equal(
        (await request(env.urls.gateway, "/_admin/summary")).body.refunds_total,
        Object.keys(state.refunds).length,
      );
    });
    for (const operation of ["payment", "refund"]) {
      for (const committed of [0, 1]) {
        test(`${operation} timeout commit=${committed} checks persisted effect before retry`, async () => {
          let body: unknown = payment();
          if (operation === "refund") {
            const p = (await create()).body;
            await pay(p);
            body = { payment_id: p.id, amount: amount("20.00") };
          }
          const key = id();
          const action = operation === "payment" ? create : refund;
          const collection = operation === "payment" ? "payments" : "refunds";
          const before = (await request(env.urls.gateway, "/_admin/state")).body;
          await env.withChaos(
            "gateway",
            { timeout_rate: 1, timeout_commit_rate: committed, hang_seconds: 2 },
            async () => {
              await assert.rejects(action(body, key, { timeout: 250 }), { name: "TimeoutError" });
              const state = (await request(env.urls.gateway, "/_admin/state")).body;
              assert.equal(
                Object.keys(state[collection]).length,
                Object.keys(before[collection]).length + committed,
              );
            },
          );
          const first = await action(body, key);
          const again = await action(body, key);
          assert.equal(first.status, 200);
          assert.equal(again.body.id, first.body.id);
          const state = (await request(env.urls.gateway, "/_admin/state")).body;
          assert.equal(
            Object.keys(state[collection]).length,
            Object.keys(before[collection]).length + 1,
          );
        });
      }
    }
    test("forced gateway errors do not create effects", async () => {
      await env.withChaos("gateway", { error_rate: 1 }, async () => {
        const response = await create();
        assert.ok([500, 503].includes(response.status));
        assert.equal(response.body.error, "gateway_unavailable");
      });
    });
    test("a container client receives a browser URL that opens on the host", async () => {
      const config = JSON.parse(await readFile(env.configFile, "utf8"));
      config.services["payment-gateway"].ports[0].published = new URL(env.urls.gateway).port;
      config.services["payment-gateway"].environment = { GATEWAY_PUBLIC_URL: env.urls.gateway };
      await writeFile(env.configFile, JSON.stringify(config));
      env.compose("up", "-d", "--no-deps", "--force-recreate", "--wait", "payment-gateway");
      env.refresh();
      await env.calm();
      const p = JSON.parse(
        env.compose(
          "exec",
          "-T",
          "partner-api",
          "node",
          "-e",
          'fetch("http://payment-gateway:8080/v1/payments",{method:"POST",headers:{"Authorization":"Basic "+Buffer.from("eventhub-shop:test_secret_change_me").toString("base64"),"Content-Type":"application/json","Idempotency-Key":process.argv[1]},body:process.argv[2]}).then(async r=>{if(r.status!==200)throw Error(await r.text());console.log(await r.text())})',
          id(),
          JSON.stringify(payment()),
        ),
      );
      const browser = new URL(p.confirmation.confirmation_url);
      assert.equal(browser.origin, env.urls.gateway);
      const page = await request(browser.origin, browser.pathname);
      assert.equal(page.status, 200);
      assert.ok(page.body.includes(`/pay/${p.id}/confirm`));
    });
    test("a short configured gateway TTL expires on inspection", async () => {
      await env.recreate("payment-gateway", { GATEWAY_PAYMENT_TTL_MINUTES: "0.01" });
      await env.calm();
      const p = (await create()).body;
      await sleep(700);
      const expired = await env.gateway(`/v1/payments/${p.id}`);
      assert.equal(expired.body.status, "canceled");
      assert.equal(expired.body.cancellation_details.reason, "expired_on_confirmation");
    });
  },
);
