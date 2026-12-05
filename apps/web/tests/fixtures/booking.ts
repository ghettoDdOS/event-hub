import type { IncomingMessage, ServerResponse } from "node:http";

import type { BookingOrder } from "@eventhub/api-client/types";

const free = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";
const paid = "68362dac-f3a5-4060-b062-a692f736143f";
const expired = "cd472c7e-a001-432b-96d0-9e4ed4ffb6a2";

export function respondBooking(request: IncomingMessage, response: ServerResponse, url: URL) {
  const match = /^\/api\/orders\/([^/]+)(\/payment)?$/.exec(url.pathname);
  if (!match) return false;
  const [, orderId, payment] = match;
  const requestId = "fixture-booking";
  response.setHeader("X-Request-ID", requestId);
  response.setHeader("X-Robots-Tag", "noindex");
  if (
    request.headers.cookie !== "eventhub_session=booking-account" ||
    ![free, paid, expired].includes(orderId)
  ) {
    response.writeHead(404, { "Content-Type": "application/problem+json" });
    response.end(
      JSON.stringify({
        type: "about:blank",
        title: "Not available",
        status: 404,
        code: "ORDER_NOT_FOUND",
        requestId,
      }),
    );
    return true;
  }
  const state =
    orderId === free
      ? { status: "confirmed" as const }
      : {
          status: orderId === expired ? ("expired" as const) : ("held" as const),
          holdExpiresAt: "2026-12-01T10:15:00Z",
        };
  const order: BookingOrder = {
    orderId,
    eventId: "75b71339-59e8-4e75-b86b-50c559d532fe",
    createdAt: "2026-12-01T10:00:00Z",
    serverNow: orderId === expired ? "2026-12-01T10:16:00Z" : "2026-12-01T10:00:00Z",
    eventStartsAt: "2026-12-02T21:30:00Z",
    state,
    price: {
      unitPriceMinor: orderId === free ? 0 : 120000,
      totalMinor: orderId === free ? 0 : 120000,
      currency: "RUB",
    },
    allowedActions: orderId === paid ? ["cancelOrder"] : [],
    participants: [
      {
        registrationId: free,
        name: "Booking Fixture",
        email: "private-profile@example.test",
        allowedActions: [],
      },
    ],
  };
  response.end(
    JSON.stringify(
      payment
        ? {
            orderId,
            serverNow: order.serverNow,
            holdExpiresAt: "2026-12-01T10:15:00Z",
            state: { status: "preparing" },
          }
        : order,
    ),
  );
  return true;
}
