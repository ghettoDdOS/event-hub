import { expect, it } from "vitest";

import { createRequestApi } from "../../src/shared/api/request-client";

it("keeps two concurrent requests and a guest isolated without forwarding unrelated cookies", async () => {
  const requests: Request[] = [];
  const transport = async (request: Request) => {
    requests.push(request);
    await Promise.resolve();
    return Response.json(
      { token: request.headers.get("cookie") ?? "guest-token" },
      { headers: { "X-Request-ID": "fixture", "Cache-Control": "no-store" } },
    );
  };
  const contexts = [
    "eventhub_session=alice; cms_session=private",
    "eventhub_session=bob",
    undefined,
  ];
  const results = await Promise.all(
    contexts.map((cookieHeader) =>
      createRequestApi({
        baseURL: "http://internal.test",
        cookieHeader,
        fetch: transport,
      }).getCsrfContext(),
    ),
  );
  expect(results.map((result) => result.token)).toEqual([
    "eventhub_session=alice",
    "eventhub_session=bob",
    "guest-token",
  ]);
  expect(requests.map((request) => request.headers.get("cookie"))).toEqual([
    "eventhub_session=alice",
    "eventhub_session=bob",
    null,
  ]);
  for (const request of requests) {
    expect(request.cache).toBe("no-store");
    expect(request.redirect).toBe("error");
    expect(request.headers.get("authorization")).toBeNull();
  }
  const repeated = await createRequestApi({
    baseURL: "http://internal.test",
    cookieHeader: contexts[0],
    fetch: transport,
  }).getCsrfContext();
  expect(repeated.token).toBe("eventhub_session=alice");
  expect(requests).toHaveLength(4);
});

it("rejects ambiguous session cookies before making a request", () => {
  expect(() =>
    createRequestApi({
      baseURL: "http://internal.test",
      cookieHeader: "eventhub_session=alice; eventhub_session=bob",
    }),
  ).toThrow("Invalid session cookie");
});
