import { ApiClientError, createBrowserClient } from "@eventhub/api-client";
import { expect, it } from "vitest";

import {
  checkSchema,
  mapCheckError,
  runApiCheck,
} from "../../src/_pages/technical/model/api-check";

it("parses trimmed input explicitly before sending the correlation header through the real client", async () => {
  const requests: Request[] = [];
  const client = createBrowserClient({
    baseURL: "https://public.test",
    fetch: async (request) => {
      requests.push(request);
      return Response.json({ status: "ready" }, { headers: { "X-Request-ID": "check-42" } });
    },
  });
  const input = { requestId: "  check-42  " };
  const result = await runApiCheck(client, checkSchema.parse(input));
  expect(result.status).toBe("ready");
  expect(input.requestId).toBe("  check-42  ");
  expect(requests[0]?.headers.get("X-Request-ID")).toBe("check-42");
  expect(requests[0]?.url).toBe("https://public.test/health/ready");
  expect(requests[0]?.credentials).toBe("include");
});

it.each(["", " ", "a b", "\r\ncookie: secret", "x".repeat(129)])(
  "rejects an invalid correlation input %j",
  (requestId) => {
    expect(checkSchema.safeParse({ requestId }).success).toBe(false);
  },
);

it("maps only known fields to localized keys and never renders upstream messages", () => {
  expect(
    mapCheckError(
      new ApiClientError("problem", {
        status: 422,
        problem: {
          type: "about:blank",
          title: "private raw diagnostic",
          status: 422,
          code: "INVALID_INPUT",
          requestId: "fixture",
          errors: { requestId: ["<script>secret</script>"], unknown: ["private"] },
        },
      }),
    ),
  ).toEqual({ form: "rejected", field: "invalidId" });
  expect(mapCheckError(new ApiClientError("problem", { status: 503 }))).toEqual({
    form: "unavailable",
  });
  expect(mapCheckError(new ApiClientError("network"))).toEqual({ form: "unavailable" });
  expect(mapCheckError(new ApiClientError("schema"))).toEqual({ form: "invalidResponse" });
  expect(mapCheckError(new Error("raw private failure"))).toEqual({ form: "unavailable" });
});
