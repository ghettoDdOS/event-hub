import { expect, it } from "vitest";

import { createBrowserClient, createServerClient } from "../../src/index";

const baseURL = "https://api.example.test";
const session = {
  account: {
    accountId: "32eb36dc-8d15-4858-a23a-c2ce2ca5a320",
    name: "Test Participant",
    emailVerified: true,
    roles: ["participant"],
    employee: false,
  },
  csrf: { token: "rotated-token" },
};
const headers = { "X-Request-ID": "req-123", "Cache-Control": "no-store" };

it("signs in and out through the validated browser transport with the current CSRF token", async () => {
  const requests: Request[] = [];
  const api = createBrowserClient({
    baseURL,
    fetch: async (request) => {
      requests.push(request);
      return request.method === "POST"
        ? Response.json(session, { headers })
        : new Response(null, { status: 204, headers });
    },
  });
  const input = { email: "participant@example.test", password: " exact password " };
  await expect(api.loginAccount(input, { csrfToken: "guest-token" })).resolves.toEqual(session);
  await expect(api.logoutAccount({ csrfToken: "rotated-token" })).resolves.toBeUndefined();
  expect(requests.map(({ method }) => method)).toEqual(["POST", "DELETE"]);
  expect(requests.map(({ url }) => url)).toEqual(Array(2).fill(`${baseURL}/api/identity/session`));
  expect(requests.map(({ credentials }) => credentials)).toEqual(["include", "include"]);
  expect(requests.map((request) => request.headers.get("X-CSRF-Token"))).toEqual([
    "guest-token",
    "rotated-token",
  ]);
  expect(await requests[0].json()).toEqual(input);
  expect(requests[1].body).toBeNull();
});

it("reads the current identity with only the allowed cookie and without caching", async () => {
  let request: Request | undefined;
  const api = createServerClient({
    baseURL,
    cookieHeader: "tracking=ignored; eventhub_session=active",
    fetch: async (outgoing) => {
      request = outgoing;
      return Response.json(session, { headers: { ...headers, "X-Robots-Tag": "noindex" } });
    },
  });
  await expect(api.getIdentitySession()).resolves.toEqual(session);
  expect(request?.headers.get("Cookie")).toBe("eventhub_session=active");
  expect(request?.cache).toBe("no-store");
});
