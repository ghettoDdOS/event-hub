import type { BookingOrderInput } from "@eventhub/api-client/types";
import { expect, it } from "vitest";

import { createBookingAttempt } from "../../src/_pages/booking/model/attempt";

const input: BookingOrderInput = {
  eventId: "75b71339-59e8-4e75-b86b-50c559d532fe",
  locale: "en",
  confirmedPriceMinor: 120000,
  participants: [{ name: "Colleague", email: "colleague@example.test" }],
};

it("reuses the exact command and key for an unchanged retry", () => {
  let sequence = 0;
  const attempt = createBookingAttempt(() => `key-${++sequence}`);
  const first = attempt.prepare(input);
  expect(attempt.prepare(structuredClone(input))).toBe(first);
  expect(sequence).toBe(1);
});

it("uses a new key after an intentional participant or confirmed price change", () => {
  let sequence = 0;
  const attempt = createBookingAttempt(() => `key-${++sequence}`);
  const first = attempt.prepare(input);
  const price = attempt.prepare({ ...input, confirmedPriceMinor: 150000 });
  expect(price.idempotencyKey).not.toBe(first.idempotencyKey);
  const participant = attempt.prepare({
    ...input,
    confirmedPriceMinor: 150000,
    participants: [{ name: "Another colleague", email: "other@example.test" }],
  });
  expect(participant.idempotencyKey).not.toBe(price.idempotencyKey);
});

it("keeps its own snapshot when a caller mutates form values", () => {
  const attempt = createBookingAttempt(() => "key");
  const value = structuredClone(input);
  const first = attempt.prepare(value);
  value.participants[0].name = "Edited";
  expect(first.input.participants[0].name).toBe("Colleague");
});
