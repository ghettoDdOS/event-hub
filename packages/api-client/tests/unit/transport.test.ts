import { expect, it } from "vitest";

import {
  getReadinessStatus200Schema,
  getReadinessStatus200HeadersSchema,
} from "../../src/generated/schemas/getReadinessSchema";
import { createValidatedTransport } from "../../src/transport/validated-fetch";
import type { TransportOptions, ResponsePolicy } from "../../src/transport/validated-fetch";

const baseURL = "https://api.example.test";
const policy: ResponsePolicy = {
  success: new Map([
    [200, getReadinessStatus200Schema],
    [204, undefined],
  ]),
  headers: getReadinessStatus200HeadersSchema,
};
function transport(fetch: TransportOptions["fetch"]) {
  return createValidatedTransport({ baseURL, credentials: "omit", fetch }, policy);
}

it("does not let an empty success variant accept an invalid body for another status", async () => {
  const send = transport(
    async () =>
      new Response('{"status":"invalid"}', {
        status: 200,
        headers: { "Content-Type": "application/json", "X-Request-ID": "req-1" },
      }),
  );
  await expect(send({ url: baseURL + "/probe", method: "GET", headers: {} })).rejects.toMatchObject(
    { kind: "schema" },
  );
});

it("never retries a write after an unknown network outcome", async () => {
  let attempts = 0;
  const send = transport(async (request) => {
    attempts++;
    expect(request.method).toBe("POST");
    expect(await request.text()).toBe("payload");
    throw new Error("secret-upstream");
  });
  await expect(
    send({ url: baseURL + "/probe", method: "POST", headers: {}, body: "payload" }),
  ).rejects.toMatchObject({ kind: "network" });
  expect(attempts).toBe(1);
});

it("rejects an empty-status response carrying a body", async () => {
  // A native Response prohibits bodies on 204; this fake represents a faulty custom fetch.
  const faulty = new Response("unexpected", { headers: { "X-Request-ID": "req-1" } });
  Object.defineProperty(faulty, "status", { value: 204 });
  await expect(
    transport(async () => faulty)({ url: baseURL + "/probe", method: "GET", headers: {} }),
  ).rejects.toMatchObject({ kind: "schema" });
});

it("rejects a URL outside the trusted origin before invoking fetch", async () => {
  let sent = false;
  const send = transport(async () => {
    sent = true;
    return new Response();
  });
  await expect(
    send({ url: "https://evil.test/probe", method: "GET", headers: {} }),
  ).rejects.toMatchObject({ kind: "schema" });
  expect(sent).toBe(false);
});
