import { expect, it, vi } from "vitest";

import { createBrowserClient, createServerClient } from "../../src";

const orderId = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";
const status = {
  orderId,
  serverNow: "2026-12-01T10:00:00Z",
  holdExpiresAt: "2026-12-01T10:15:00Z",
  state: { status: "preparing" },
};
const headers = { "X-Request-ID": "payment-client", "Cache-Control": "no-store" };

it("reads payment status with browser-safe headers and no CSRF or mutation", async () => {
  const fetch = vi.fn(async (_request: Request) => Response.json(status, { headers }));
  const api = createBrowserClient({ baseURL: "https://api.example.test", fetch });
  await expect(api.getOrderPayment(orderId)).resolves.toEqual(status);
  const request = fetch.mock.calls[0][0];
  expect(request.method).toBe("GET");
  expect(request.cache).toBe("no-store");
  expect(request.headers.has("x-csrf-token")).toBe(false);
  expect(request.url).toBe(`https://api.example.test/api/orders/${orderId}/payment`);
});

it("rejects a response for a different order and an unsafe payment redirect", async () => {
  const fetch = vi.fn(async () =>
    Response.json({ ...status, orderId: "75b71339-59e8-4e75-b86b-50c559d532fe" }, { headers }),
  );
  const api = createBrowserClient({ baseURL: "https://api.example.test", fetch });
  await expect(api.getOrderPayment(orderId)).rejects.toMatchObject({ kind: "schema" });
  fetch.mockImplementation(async () =>
    Response.json(
      { ...status, state: { status: "awaitingPayment", redirectUrl: "javascript:alert(1)" } },
      { headers },
    ),
  );
  await expect(api.getOrderPayment(orderId)).rejects.toMatchObject({ kind: "schema" });
});

it("requires private server headers and forwards only the session cookie", async () => {
  const fetch = vi.fn(async (_request: Request) =>
    Response.json(status, { headers: { ...headers, "X-Robots-Tag": "noindex" } }),
  );
  const api = createServerClient({
    baseURL: "https://api.example.test",
    fetch,
    cookieHeader: "tracking=ignored; eventhub_session=allowed",
  });
  await expect(api.getOrderPayment(orderId)).resolves.toEqual(status);
  expect(fetch.mock.calls[0][0].headers.get("cookie")).toBe("eventhub_session=allowed");
});
