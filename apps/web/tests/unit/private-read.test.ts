import { ApiClientError } from "@eventhub/api-client";
import { afterEach, expect, it, vi } from "vitest";

import { readPrivate } from "../../src/shared/api/private-read";

vi.mock("server-only", () => ({}));
vi.mock("../../src/shared/api/server", () => ({
  createWebServerApi: async () => ({}),
}));

const requestId = "0123456789abcdef0123456789abcdef";

afterEach(() => vi.restoreAllMocks());

it("correlates an API outage in the server log without returning or logging private details", async () => {
  const stderr = vi.spyOn(process.stderr, "write").mockReturnValue(true);
  const error = new ApiClientError("problem", {
    status: 503,
    requestId,
    problem: {
      status: 503,
      type: "about:blank",
      title: "Private upstream detail",
      code: "CMS_ASSIGNMENT_UNAVAILABLE",
      requestId,
    },
  });

  await expect(readPrivate(async () => Promise.reject(error))).resolves.toEqual({
    kind: "unavailable",
  });
  expect(stderr).toHaveBeenCalledTimes(1);
  expect(JSON.parse(String(stderr.mock.calls[0]?.[0]))).toEqual({
    message: "private_api_read_failed",
    requestId,
    status: 503,
  });
});

it.each([
  {
    error: new ApiClientError("problem", { status: 403, requestId }),
    kind: "denied",
  },
  {
    error: new ApiClientError("problem", { status: 503, requestId: `${requestId}\n` }),
    kind: "unavailable",
  },
  { error: new ApiClientError("network"), kind: "unavailable" },
  { error: new ApiClientError("schema", { status: 503, requestId }), kind: "unavailable" },
])(
  "does not log an access denial or an unverified correlation ID ($error.kind)",
  async ({ error, kind }) => {
    const stderr = vi.spyOn(process.stderr, "write").mockReturnValue(true);

    await expect(readPrivate(async () => Promise.reject(error))).resolves.toEqual({ kind });
    expect(stderr).not.toHaveBeenCalled();
  },
);
