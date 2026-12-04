import { ApiClientError, type EventHubClient } from "@eventhub/api-client";
import type { BookingOrder, OrderPaymentStatus } from "@eventhub/api-client/types";

type Snapshot =
  | { kind: "owned"; order: BookingOrder; payment: OrderPaymentStatus["state"] | null }
  | { kind: "guest" | "missing" | "unavailable" };

export async function readOrder(
  api: Pick<EventHubClient, "getBookingOrder" | "getOrderPayment">,
  orderId: string,
  signal?: AbortSignal,
): Promise<Snapshot> {
  try {
    const order = await api.getBookingOrder(orderId, { signal });
    if (order.orderId !== orderId) return { kind: "unavailable" };
    if (order.state.status !== "held" || order.price.totalMinor === 0)
      return { kind: "owned", order, payment: null };
    const payment = await api.getOrderPayment(orderId, { signal });
    if (payment.orderId !== orderId) return { kind: "unavailable" };
    return { kind: "owned", order, payment: payment.state };
  } catch (error) {
    if (error instanceof ApiClientError && error.kind === "problem") {
      if (error.status === 401) return { kind: "guest" };
      if (error.status === 404) return { kind: "missing" };
    }
    return { kind: "unavailable" };
  }
}
