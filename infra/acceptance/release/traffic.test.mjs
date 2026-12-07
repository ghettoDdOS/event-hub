import assert from "node:assert/strict";
import { test } from "node:test";

import { summarizeTraffic } from "./traffic.mjs";

const switches = [
  { slot: "green", startedAt: 200, finishedAt: 300 },
  { slot: "blue", startedAt: 500, finishedAt: 600 },
];
const samples = [
  { slot: "blue", startedAt: 100, finishedAt: 120, ok: true },
  { slot: "blue", startedAt: 190, finishedAt: 210, ok: true },
  { slot: "green", startedAt: 310, finishedAt: 330, ok: true },
  { slot: "green", startedAt: 510, finishedAt: 550, ok: true },
  { slot: "blue", startedAt: 610, finishedAt: 630, ok: true },
];

test("requires a sampled baseline, both transitions and the final rollback", () => {
  const result = summarizeTraffic(samples, switches);
  assert.equal(result.passed, true);
  assert.equal(result.requests, 5);
  assert.deepEqual(result.switchRequests, [1, 1]);
  assert.equal(result.maxStartGapMs, 200);
  assert.equal(result.p95Ms, 40);
  assert.equal(summarizeTraffic(samples.slice(0, -1), switches).passed, false);
  assert.equal(
    summarizeTraffic(
      samples.filter((_, i) => i !== 1),
      switches,
    ).passed,
    false,
  );
});

test("does not hide client failures or accept a stale slot after a switch", () => {
  const failed = samples.with(1, { ...samples[1], ok: false, slot: null });
  const result = summarizeTraffic(failed, switches);
  assert.equal(result.passed, false);
  assert.equal(result.errors, 1);
  assert.equal(
    summarizeTraffic(samples.with(2, { ...samples[2], slot: "blue" }), switches).passed,
    false,
  );
});
