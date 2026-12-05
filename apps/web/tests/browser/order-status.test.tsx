import { ApiClientError, type EventHubClient } from "@eventhub/api-client";
import type { BookingOrder } from "@eventhub/api-client/types";
import { flushSync } from "react-dom";
import { createRoot, type Root } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import { page } from "vitest/browser";

import { OrderStatus } from "../../src/_pages/booking/ui/order-status";
import en from "../../src/shared/i18n/messages/en.json";

const orderId = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";
const initial: BookingOrder = {
  orderId,
  eventId: "75b71339-59e8-4e75-b86b-50c559d532fe",
  createdAt: "2026-12-01T10:00:00Z",
  serverNow: "2026-12-01T10:00:00Z",
  eventStartsAt: "2026-12-02T10:00:00Z",
  state: { status: "held", holdExpiresAt: "2026-12-01T10:15:00Z" },
  price: { unitPriceMinor: 120000, totalMinor: 120000, currency: "RUB" },
  allowedActions: [],
  participants: [
    {
      registrationId: orderId,
      name: "Profile Owner",
      email: "private@example.test",
      allowedActions: [],
    },
  ],
};
let root: Root | undefined;
afterEach(() => {
  flushSync(() => root?.unmount());
  document.body.replaceChildren();
});
function render(order = initial) {
  const getBookingOrder = vi.fn<EventHubClient["getBookingOrder"]>(async () => order);
  const getOrderPayment = vi.fn<EventHubClient["getOrderPayment"]>(async () => ({
    orderId,
    serverNow: order.serverNow,
    holdExpiresAt: "2026-12-01T10:15:00Z",
    state: { status: "preparing" },
  }));
  const node = document.createElement("div");
  document.body.append(node);
  root = createRoot(node);
  flushSync(() =>
    root!.render(
      <OrderStatus
        initial={order}
        locale="en"
        messages={en.Order}
        client={{ getBookingOrder, getOrderPayment }}
      />,
    ),
  );
  return { getBookingOrder, getOrderPayment };
}

it("waits for the order to confirm even after the payment reports success", async () => {
  const api = render();
  await expect.element(page.getByText(en.Order.preparing)).toBeVisible();
  const status = page.getByRole("status");
  const region = status.element();
  await expect.element(status.getByRole("paragraph").last()).toHaveTextContent(en.Order.preparing);
  await expect.element(page.getByRole("link", { name: /^Pay/ })).not.toBeInTheDocument();
  api.getOrderPayment.mockResolvedValue({
    orderId,
    serverNow: initial.serverNow,
    holdExpiresAt: "2026-12-01T10:15:00Z",
    state: { status: "succeeded" },
  });
  await page.getByRole("button", { name: "Check status" }).click();
  await expect.element(page.getByText(en.Order.succeeded)).toBeVisible();
  expect(status.element()).toBe(region);
  await expect.element(page.getByText(en.Order.confirmed, { exact: true })).not.toBeInTheDocument();
  api.getBookingOrder.mockResolvedValue({ ...initial, state: { status: "confirmed" } });
  await page.getByRole("button", { name: "Check status" }).click();
  await expect.element(page.getByText(en.Order.confirmed, { exact: true })).toBeVisible();
  expect(status.element()).toBe(region);
  await expect.element(status.getByRole("paragraph")).toHaveTextContent(en.Order.confirmed);
  await expect.element(page.getByRole("link", { name: /^Pay/ })).not.toBeInTheDocument();
});

it("shows only the server payment URL for a payable unexpired hold", async () => {
  const api = render();
  await expect.element(page.getByText(en.Order.preparing)).toBeVisible();
  const redirectUrl = `https://gateway.example.test/pay/${orderId}`;
  api.getOrderPayment.mockResolvedValue({
    orderId,
    serverNow: initial.serverNow,
    holdExpiresAt: "2026-12-01T10:15:00Z",
    state: { status: "awaitingPayment", redirectUrl },
  });
  await page.getByRole("button", { name: "Check status" }).click();
  await expect
    .element(page.getByRole("link", { name: /^Pay/ }))
    .toHaveAttribute("href", redirectUrl);
  api.getBookingOrder.mockResolvedValue({
    ...initial,
    state: { status: "expired", holdExpiresAt: "2026-12-01T10:15:00Z" },
  });
  await page.getByRole("button", { name: "Check status" }).click();
  await expect.element(page.getByText(en.Order.expired)).toBeVisible();
  await expect.element(page.getByRole("link", { name: /^Pay/ })).not.toBeInTheDocument();
});

it("removes participant details when the session expires during a refresh", async () => {
  const api = render();
  await expect.element(page.getByText(en.Order.preparing)).toBeVisible();
  api.getBookingOrder.mockRejectedValue(new ApiClientError("problem", { status: 401 }));
  await page.getByRole("button", { name: "Check status" }).click();
  await expect.element(page.getByRole("alert")).toHaveTextContent(en.Order.sessionExpired);
  await expect.element(page.getByText("private@example.test")).not.toBeInTheDocument();
  await expect
    .element(page.getByRole("link", { name: "Sign in again" }))
    .toHaveAttribute(
      "href",
      `/en/sign-in?${new URLSearchParams({ next: `/en/orders/${orderId}` })}`,
    );
});
