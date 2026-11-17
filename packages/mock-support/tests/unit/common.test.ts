import { mkdtemp, readFile, rm } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";

import { afterEach, describe, expect, test, vi } from "vitest";

import { envNumber, HttpError, JsonStore, makeChaos, parseJson } from "../../common.js";

afterEach(() => {
  vi.unstubAllEnvs();
  vi.useRealTimers();
});

describe("JSON request validation", () => {
  test.each([
    ["", {}],
    ["{}", {}],
    ['{"amount":{"value":"100.00"}}', { amount: { value: "100.00" } }],
  ])("accepts an object body %j", (raw, expected) => {
    expect(parseJson(raw)).toEqual(expected);
  });

  test.each(["null", "[]", "true", "42", '"text"', "{"])(
    "rejects a non-object or malformed body %j as an HTTP validation error",
    (raw) => {
      expect(() => parseJson(raw)).toThrow(
        expect.objectContaining({ status: 400, code: "invalid_json" }),
      );
    },
  );
});

test("numeric settings distinguish an empty value, zero and an invalid number", () => {
  vi.stubEnv("EVENTHUB_UNIT_NUMBER", undefined);
  expect(envNumber("EVENTHUB_UNIT_NUMBER", 17)).toBe(17);
  vi.stubEnv("EVENTHUB_UNIT_NUMBER", "");
  expect(envNumber("EVENTHUB_UNIT_NUMBER", 17)).toBe(17);
  vi.stubEnv("EVENTHUB_UNIT_NUMBER", "0");
  expect(envNumber("EVENTHUB_UNIT_NUMBER", 17)).toBe(0);
  vi.stubEnv("EVENTHUB_UNIT_NUMBER", "invalid");
  expect(() => envNumber("EVENTHUB_UNIT_NUMBER", 17)).toThrow();
});

describe("fault profile validation", () => {
  const createChaos = () =>
    makeChaos({
      error_rate: { env: "EVENTHUB_UNIT_RATE", def: 0.1 },
      latency: { env: "EVENTHUB_UNIT_LATENCY", def: 300 },
    });

  test("a rejected patch cannot partially change the active profile", () => {
    vi.stubEnv("EVENTHUB_UNIT_RATE", "");
    vi.stubEnv("EVENTHUB_UNIT_LATENCY", "");
    const chaos = createChaos();
    expect(() => chaos.update({ latency: 0, error_rate: 1.1 })).toThrow(HttpError);
    expect(chaos.values).toEqual({ error_rate: 0.1, latency: 300 });
    expect(() => chaos.update({ latency: 0, unknown: 1 })).toThrow(
      expect.objectContaining({ code: "unknown_chaos_key" }),
    );
    expect(chaos.values).toEqual({ error_rate: 0.1, latency: 300 });
  });

  test("reset restores environment settings rather than the last patch", () => {
    vi.stubEnv("EVENTHUB_UNIT_RATE", "0.25");
    vi.stubEnv("EVENTHUB_UNIT_LATENCY", "150");
    const chaos = createChaos();
    expect(chaos.update({ error_rate: 0, latency: 0 })).toEqual({
      error_rate: 0,
      latency: 0,
    });
    expect(chaos.reset()).toEqual({ error_rate: 0.25, latency: 150 });
  });
});

test("JSON state is saved after 500 ms and restored by a new store", async ({ onTestFinished }) => {
  const directory = await mkdtemp(join(tmpdir(), "eventhub-unit-"));
  let store: InstanceType<typeof JsonStore> | undefined;
  onTestFinished(async () => {
    try {
      store?.save();
    } finally {
      await rm(directory, { recursive: true, force: true });
    }
  });
  const file = join(directory, "state.json");
  vi.useFakeTimers();
  store = new JsonStore(file, { payments: {} });
  store.data.payments.one = { status: "pending" };
  store.touch();
  await vi.advanceTimersByTimeAsync(499);
  await expect(readFile(file, "utf8")).rejects.toMatchObject({ code: "ENOENT" });
  store.data.payments.one.status = "succeeded";
  store.touch();
  await vi.advanceTimersByTimeAsync(1);
  expect(JSON.parse(await readFile(file, "utf8"))).toEqual({
    payments: { one: { status: "succeeded" } },
  });
  expect(new JsonStore(file, { payments: {}, refunds: {} }).data).toEqual({
    payments: { one: { status: "succeeded" } },
    refunds: {},
  });
});
