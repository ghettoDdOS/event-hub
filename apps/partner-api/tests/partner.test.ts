import assert from "node:assert/strict";

import { afterAll, beforeAll, describe, test } from "vitest";

import { request, startEnvironment, ticket } from "../../../packages/test-support/helpers.ts";

describe(
  "partner retains validation, deliberate duplicates and ambiguous outcomes",
  { timeout: 180_000 },
  () => {
    let env: Awaited<ReturnType<typeof startEnvironment>>;
    let cleanup: (() => Promise<void>) | undefined;
    beforeAll(async () => {
      env = await startEnvironment((fn) => (cleanup = fn));
    });
    afterAll(() => cleanup?.());
    const issue = (
      body: unknown = ticket(),
      options: NonNullable<Parameters<typeof request>[2]> = {},
    ) => env.partner("/api/v1/tickets", { method: "POST", body, ...options });
    const read = (order: string) =>
      env.partner(`/api/v1/tickets?order_id=${encodeURIComponent(order)}`);
    const cancel = (id: string, options: NonNullable<Parameters<typeof request>[2]> = {}) =>
      env.partner(`/api/v1/tickets/${id}/cancel`, { method: "POST", ...options });
    test("auth, validation, issue, lookup and repeat cancellation", async () => {
      assert.equal(
        (await request(env.urls.partner, "/api/v1/tickets", { method: "POST", body: ticket() }))
          .status,
        401,
      );
      for (const body of [
        {},
        ticket({ event_id: "" }),
        ticket({ attendee: { name: "x", email: "bad" } }),
      ]) {
        const result = await issue(body);
        assert.equal(result.status, 400);
        assert.equal(result.body.error, "invalid_request");
      }
      assert.equal((await env.partner("/api/v1/tickets")).status, 400);
      assert.equal((await env.partner("/api/v1/tickets/missing")).status, 404);
      const body = ticket();
      const created = await issue(body);
      assert.equal(created.status, 201);
      assert.deepEqual(created.body.attendee, body.attendee);
      assert.equal(created.body.status, "issued");
      assert.equal(created.body.canceled_at, null);
      assert.deepEqual(
        (await env.partner(`/api/v1/tickets/${created.body.ticket_id}`)).body,
        created.body,
      );
      const canceled = await cancel(created.body.ticket_id);
      assert.equal(canceled.status, 200);
      assert.equal(canceled.body.status, "canceled");
      assert.deepEqual((await cancel(created.body.ticket_id)).body, canceled.body);
      assert.deepEqual((await read(body.order_id)).body.items, [canceled.body]);
      const supplementary = "\u{1D11E}";
      for (const field of ["order_id", "event_id"]) {
        const accepted = await issue(ticket({ [field]: supplementary.repeat(50) }));
        assert.equal(accepted.status, 201, field);
        assert.equal(accepted.body[field], supplementary.repeat(50), field);
        const rejected = await issue(ticket({ [field]: supplementary.repeat(51) }));
        assert.equal(rejected.status, 400, field);
        assert.equal(rejected.body.error, "invalid_request", field);
      }
    });
    test("duplicate rate zero returns the active ticket; one issues a second", async () => {
      const body = ticket();
      const first = await issue(body);
      const conflict = await issue(body);
      assert.equal(conflict.status, 409);
      assert.equal(conflict.body.error, "already_issued");
      assert.equal(conflict.body.ticket_id, first.body.ticket_id);
      await env.withChaos("partner", { duplicate_rate: 1 }, async () => {
        const second = await issue(body);
        assert.equal(second.status, 201);
        assert.notEqual(second.body.ticket_id, first.body.ticket_id);
        const list: { status: string; ticket_id: string }[] = (await read(body.order_id)).body
          .items;
        assert.equal(list.filter((item) => item.status === "issued").length, 2);
        const summary = (await request(env.urls.partner, "/_admin/summary")).body;
        assert.deepEqual(summary.orders_with_duplicate_tickets, [
          { order_id: body.order_id, ticket_ids: list.map((item) => item.ticket_id) },
        ]);
      });
    });
    test("forced errors and slow latency are visible without random success retries", async () => {
      await env.withChaos("partner", { error_rate: 1 }, async () => {
        const response = await issue();
        assert.ok([500, 502].includes(response.status));
        assert.equal(response.body.error, "partner_error");
      });
      await env.withChaos("partner", { slow_rate: 1, slow_max_seconds: 5 }, async () => {
        const started = Date.now();
        assert.equal((await issue()).status, 201);
        assert.ok(Date.now() - started >= 4_900);
      });
    });
    for (const operation of ["issue", "cancel"]) {
      for (const committed of [0, 1]) {
        test(`${operation} timeout commit=${committed} is reconciled by order lookup`, async () => {
          const body = ticket();
          const existing = operation === "cancel" ? (await issue(body)).body : null;
          await env.withChaos(
            "partner",
            { timeout_rate: 1, timeout_commit_rate: committed, hang_seconds: 2 },
            async () => {
              await assert.rejects(
                operation === "issue"
                  ? issue(body, { timeout: 250 })
                  : cancel(existing.ticket_id, { timeout: 250 }),
                { name: "TimeoutError" },
              );
            },
          );
          const items = (await read(body.order_id)).body.items;
          if (operation === "issue") {
            assert.equal(items.length, committed);
            if (committed) {
              assert.equal(items[0].status, "issued");
              assert.equal((await issue(body)).body.ticket_id, items[0].ticket_id);
            } else assert.equal((await issue(body)).status, 201);
          } else {
            assert.equal(items.length, 1);
            assert.equal(items[0].status, committed ? "canceled" : "issued");
            assert.equal((await cancel(existing.ticket_id)).body.status, "canceled");
          }
        });
      }
    }
  },
);
