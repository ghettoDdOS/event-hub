import type { IncomingMessage, ServerResponse } from "node:http";

export const freeOrder = "a14114fb-698b-4ce8-84cf-c81bbb21327e";
export const heldOrder = "a24114fb-698b-4ce8-84cf-c81bbb21327e";
export const expiredOrder = "a34114fb-698b-4ce8-84cf-c81bbb21327e";
export const eventId = "75b71339-59e8-4e75-b86b-50c559d532fe";
export const gateway = "https://gateway.fixture.test/pay/135eca36-fb5b-4642-a776-59afdbf294a9";

export function fixtureOrder(orderId: string, state: "confirmed" | "held" | "expired") {
  const holdExpiresAt = "2026-11-27T17:15:00Z";
  return {
    orderId,
    eventId,
    createdAt: "2026-11-27T17:00:00Z",
    serverNow: state === "expired" ? holdExpiresAt : "2026-11-27T17:05:00Z",
    state: state === "confirmed" ? { status: state } : { status: state, holdExpiresAt },
    price: {
      unitPriceMinor: orderId === freeOrder ? 0 : 5000,
      totalMinor: orderId === freeOrder ? 0 : 5000,
      currency: "RUB",
    },
    eventStartsAt: "2026-12-02T21:30:00Z",
    allowedActions: [],
    participants: [
      {
        registrationId: "a44114fb-698b-4ce8-84cf-c81bbb21327e",
        name: "Fixture Colleague",
        email: "colleague@example.test",
        allowedActions: [],
      },
    ],
  };
}

export function respondOrders(request: IncomingMessage, response: ServerResponse, url: URL) {
  const match = /^\/api\/orders\/([^/]+)(\/payment)?$/.exec(url.pathname);
  if (request.method !== "GET" || !match) return false;
  const [, id, payment] = match;
  const cookie = request.headers.cookie;
  const status =
    cookie === "eventhub_session=fixture-identity" || cookie === "eventhub_session=fixture-other"
      ? cookie === "eventhub_session=fixture-other" ||
        ![freeOrder, heldOrder, expiredOrder].includes(id)
        ? 404
        : 200
      : 401;
  const requestId = "fixture-order";
  response.setHeader("X-Request-ID", requestId);
  response.setHeader("X-Robots-Tag", "noindex");
  if (status !== 200) {
    response.writeHead(status, { "Content-Type": "application/problem+json" });
    response.end(
      JSON.stringify({
        type: "about:blank",
        title: "Not available",
        status,
        requestId,
        code: status === 401 ? "AUTHENTICATION_REQUIRED" : "ORDER_NOT_FOUND",
      }),
    );
  } else if (payment) {
    response.end(
      JSON.stringify({
        orderId: id,
        serverNow: "2026-11-27T17:05:00Z",
        holdExpiresAt: "2026-11-27T17:15:00Z",
        state: { status: "awaitingPayment", redirectUrl: gateway },
      }),
    );
  } else {
    response.end(
      JSON.stringify(
        fixtureOrder(id, id === freeOrder ? "confirmed" : id === heldOrder ? "held" : "expired"),
      ),
    );
  }
  return true;
}
