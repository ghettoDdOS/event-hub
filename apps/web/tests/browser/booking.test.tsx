import { ApiClientError, type EventHubClient } from "@eventhub/api-client";
import type { BookingAcceptance, IdentitySession } from "@eventhub/api-client/types";
import { flushSync } from "react-dom";
import { createRoot, type Root } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import { page } from "vitest/browser";

import "../../src/_app/styles/globals.css";
import { BookingForm } from "../../src/_pages/booking/ui/booking-form";
import en from "../../src/shared/i18n/messages/en.json";

const eventId = "75b71339-59e8-4e75-b86b-50c559d532fe";
const orderId = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";
const profile: IdentitySession = {
  account: {
    accountId: orderId,
    name: "Profile Owner",
    emailVerified: true,
    roles: ["participant"],
    employee: false,
  },
  email: "owner@example.test",
  csrf: { token: "profile-token" },
};
const accepted: BookingAcceptance = {
  orderId,
  eventId,
  createdAt: "2026-12-01T10:00:00Z",
  serverNow: "2026-12-01T10:00:00Z",
  state: { status: "confirmed" },
  price: { unitPriceMinor: 0, totalMinor: 0, currency: "RUB" },
};
let root: Root | undefined;
afterEach(() => {
  flushSync(() => root?.unmount());
  document.body.replaceChildren();
});

function render(mode: "self" | "group", priceMinor = 0) {
  const getIdentitySession = vi.fn<EventHubClient["getIdentitySession"]>(async () => profile);
  const getCsrfContext = vi.fn<EventHubClient["getCsrfContext"]>(async () => ({
    token: "booking-token",
  }));
  const createBookingOrder = vi.fn<EventHubClient["createBookingOrder"]>(async () => accepted);
  const onSuccess = vi.fn();
  const node = document.createElement("div");
  document.body.append(node);
  root = createRoot(node);
  flushSync(() =>
    root!.render(
      <BookingForm
        eventId={eventId}
        mode={mode}
        locale="en"
        priceMinor={priceMinor}
        messages={en.Booking}
        client={{ getIdentitySession, getCsrfContext, createBookingOrder }}
        onSuccess={onSuccess}
      />,
    ),
  );
  return { getIdentitySession, getCsrfContext, createBookingOrder, onSuccess };
}

function problem(code: string) {
  return new ApiClientError("problem", {
    status: 409,
    problem: {
      type: "about:blank",
      title: "Ignored diagnostic",
      status: 409,
      code,
      requestId: "test",
    },
  });
}

it("books one place using the current profile without participant inputs", async () => {
  const api = render("self");
  await expect.element(page.getByText("Profile Owner")).toBeVisible();
  await expect.element(page.getByRole("textbox")).not.toBeInTheDocument();
  await page.getByRole("button", { name: "Confirm registration", exact: true }).click();
  await expect.poll(() => api.onSuccess.mock.calls.length).toBe(1);
  expect(api.createBookingOrder).toHaveBeenCalledWith(
    {
      eventId,
      locale: "en",
      confirmedPriceMinor: 0,
      participants: [{ name: profile.account.name, email: profile.email }],
    },
    {
      csrfToken: "booking-token",
      idempotencyKey: expect.any(String),
      signal: expect.any(AbortSignal),
    },
  );
});

it("keeps colleagues after a capacity refusal and never reports success", async () => {
  const api = render("group");
  api.createBookingOrder.mockRejectedValue(problem("INSUFFICIENT_CAPACITY"));
  await page.getByRole("textbox", { name: "Name 1", exact: true }).fill("Colleague");
  await page
    .getByRole("textbox", { name: "Email address 1", exact: true })
    .fill("colleague@example.test");
  await page.getByRole("button", { name: "Confirm registration", exact: true }).click();
  await expect.element(page.getByRole("alert")).toHaveTextContent(en.Booking.capacity);
  await expect.element(page.getByText(en.Booking.capacity, { exact: true })).toHaveFocus();
  await expect
    .element(page.getByRole("textbox", { name: "Name 1", exact: true }))
    .toHaveValue("Colleague");
  expect(api.onSuccess).not.toHaveBeenCalled();
  expect(api.createBookingOrder.mock.calls[0][0].participants).toEqual([
    { name: "Colleague", email: "colleague@example.test" },
  ]);
});

it("retries a lost response with the same idempotency key", async () => {
  const api = render("self");
  api.createBookingOrder.mockRejectedValueOnce(new ApiClientError("network"));
  await expect.element(page.getByText("Profile Owner")).toBeVisible();
  await page.getByRole("button", { name: "Confirm registration", exact: true }).click();
  await expect.element(page.getByRole("alert")).toHaveTextContent(en.Booking.unknown);
  await page.getByRole("button", { name: "Confirm registration", exact: true }).click();
  await expect.poll(() => api.onSuccess.mock.calls.length).toBe(1);
  expect(api.createBookingOrder.mock.calls[1][1].idempotencyKey).toBe(
    api.createBookingOrder.mock.calls[0][1].idempotencyKey,
  );
});

it("requires a separate acknowledgement before submitting a changed price", async () => {
  const api = render("self", 120000);
  api.createBookingOrder.mockRejectedValueOnce(
    new ApiClientError("problem", {
      status: 409,
      problem: {
        type: "about:blank",
        title: "Changed",
        status: 409,
        code: "PRICE_CHANGED",
        requestId: "test",
      },
      currentPrice: { unitPriceMinor: 150000, totalMinor: 150000, currency: "RUB" },
    }),
  );
  await expect.element(page.getByText("Profile Owner")).toBeVisible();
  await page.getByRole("button", { name: "Place order", exact: true }).click();
  await expect.element(page.getByRole("alert")).toHaveTextContent(en.Booking.priceChanged);
  expect(api.createBookingOrder).toHaveBeenCalledTimes(1);
  await expect
    .element(page.getByRole("button", { name: "Place order", exact: true }))
    .toBeDisabled();
  await page.getByRole("button", { name: "Accept new price" }).click();
  expect(api.createBookingOrder).toHaveBeenCalledTimes(1);
  await page.getByRole("button", { name: "Place order", exact: true }).click();
  await expect.poll(() => api.onSuccess.mock.calls.length).toBe(1);
  expect(api.createBookingOrder.mock.calls[1][0].confirmedPriceMinor).toBe(150000);
  expect(api.createBookingOrder.mock.calls[1][1].idempotencyKey).not.toBe(
    api.createBookingOrder.mock.calls[0][1].idempotencyKey,
  );
});

it("adds at most three colleagues and removes a participant without losing the others", async () => {
  const api = render("group");
  await page.getByRole("textbox", { name: "Name 1", exact: true }).fill("First");
  await page
    .getByRole("textbox", { name: "Email address 1", exact: true })
    .fill("first@example.test");
  await page.getByRole("button", { name: "Add participant" }).click();
  await page.getByRole("textbox", { name: "Name 2", exact: true }).fill("Second");
  await page
    .getByRole("textbox", { name: "Email address 2", exact: true })
    .fill("second@example.test");
  await page.getByRole("button", { name: "Add participant" }).click();
  await expect.element(page.getByRole("button", { name: "Add participant" })).toBeDisabled();
  await page.getByRole("button", { name: "Remove participant 3" }).click();
  await expect
    .element(page.getByRole("textbox", { name: "Name 2", exact: true }))
    .toHaveValue("Second");
  await page.getByRole("button", { name: "Confirm registration", exact: true }).click();
  await expect.poll(() => api.onSuccess.mock.calls.length).toBe(1);
  expect(api.createBookingOrder.mock.calls[0][0].participants).toEqual([
    { name: "First", email: "first@example.test" },
    { name: "Second", email: "second@example.test" },
  ]);
});

it("focuses the first invalid field without sending an incomplete group", async () => {
  const api = render("group");
  await page.getByRole("button", { name: "Confirm registration", exact: true }).click();
  await expect.element(page.getByRole("textbox", { name: "Name 1", exact: true })).toHaveFocus();
  await expect.element(page.getByText("Enter a name.")).toBeVisible();
  expect(api.createBookingOrder).not.toHaveBeenCalled();
});

it("localizes an API field error and focuses it without losing the other input", async () => {
  const api = render("group");
  api.createBookingOrder.mockRejectedValue(
    new ApiClientError("problem", {
      status: 422,
      problem: {
        type: "about:blank",
        title: "Ignored",
        code: "VALIDATION_FAILED",
        status: 422,
        requestId: "test",
        errors: { "participants[0].email": ["Raw diagnostic must not render"] },
      },
    }),
  );
  await page.getByRole("textbox", { name: "Name 1", exact: true }).fill("Colleague");
  await page
    .getByRole("textbox", { name: "Email address 1", exact: true })
    .fill("colleague@example.test");
  await page.getByRole("button", { name: "Confirm registration", exact: true }).click();
  await expect.element(page.getByText(en.Booking.emailError)).toBeVisible();
  await expect
    .element(page.getByRole("textbox", { name: "Email address 1", exact: true }))
    .toHaveFocus();
  await expect
    .element(page.getByRole("textbox", { name: "Name 1", exact: true }))
    .toHaveValue("Colleague");
  await expect.element(page.getByText("Raw diagnostic must not render")).not.toBeInTheDocument();
});
