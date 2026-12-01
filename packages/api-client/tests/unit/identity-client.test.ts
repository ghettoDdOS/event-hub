import { expect, it, vi } from "vitest";

import { createBrowserClient, createServerClient } from "../../src/index";

const baseURL = "https://api.example.test";
const token = "a".repeat(43);
const session = {
  account: {
    accountId: "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd",
    name: "Example Person",
    emailVerified: true,
    roles: ["participant"],
    employee: false,
  },
  email: "profile@example.test",
  csrf: { token },
};
const headers = { "X-Request-ID": "identity-test", "Cache-Control": "no-store" };

it("reads the authoritative profile with only the allowlisted server cookie", async () => {
  const fetch = vi.fn(async (_request: Request) =>
    Response.json(session, { headers: { ...headers, "X-Robots-Tag": "noindex" } }),
  );
  const api = createServerClient({
    baseURL,
    cookieHeader: "other=private; eventhub_session=allowed",
    fetch,
  });
  await expect(api.getIdentitySession()).resolves.toEqual(session);
  const [request] = fetch.mock.calls[0]!;
  expect(request.headers.get("cookie")).toBe("eventhub_session=allowed");
  expect(request.cache).toBe("no-store");
});

it("validates browser login and logout without requiring browser-hidden response headers", async () => {
  const fetch = vi.fn(async (request: Request) =>
    request.method === "DELETE"
      ? new Response(null, { status: 204, headers })
      : Response.json(session, { headers }),
  );
  const api = createBrowserClient({ baseURL, fetch });
  await expect(
    api.loginAccount(
      { email: "input@example.test", password: "  exact password  " },
      { csrfToken: token },
    ),
  ).resolves.toEqual(session);
  await expect(api.logoutAccount({ csrfToken: token })).resolves.toBeUndefined();
  const [login] = fetch.mock.calls[0]!;
  const [logout] = fetch.mock.calls[1]!;
  expect(await login.json()).toEqual({
    email: "input@example.test",
    password: "  exact password  ",
  });
  expect(login.headers.get("x-csrf-token")).toBe(token);
  expect(logout.headers.get("x-csrf-token")).toBe(token);
  expect(logout.body).toBeNull();
});

it("does not send a server-side session mutation", async () => {
  const fetch = vi.fn();
  const api = createServerClient({ baseURL, fetch });
  await expect(api.logoutAccount({ csrfToken: token })).rejects.toMatchObject({ kind: "schema" });
  expect(fetch).not.toHaveBeenCalled();
});

it("sends an email verification proof only in a validated POST body", async () => {
  const fetch = vi.fn(async (_request: Request) => new Response(null, { status: 204, headers }));
  const api = createBrowserClient({ baseURL, fetch });
  const proof = "A".repeat(43);
  await api.verifyAccountEmail(
    { proof, password: "strong example password" },
    { csrfToken: token },
  );
  const [request] = fetch.mock.calls[0]!;
  expect(request.method).toBe("POST");
  expect(request.url).not.toContain(proof);
  expect(await request.json()).toEqual({ proof, password: "strong example password" });
});
