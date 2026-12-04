import { expect, it } from "vitest";

import { bookingCommand } from "../../src/_pages/booking/model/command";

const original = {
  eventId: "75b71339-59e8-4e75-b86b-50c559d532fe",
  locale: "en" as const,
  confirmedPriceMinor: 10000,
  participants: [{ name: "Colleague", email: "person@example.test" }],
};

it("reuses the original key only when retrying the same command", () => {
  let sequence = 0;
  const key = () => `key-${++sequence}`;
  const first = bookingCommand(original, null, key);
  expect(first.key).toBe("key-1");
  expect(bookingCommand(structuredClone(original), first, key)).toBe(first);
  const repriced = bookingCommand({ ...original, confirmedPriceMinor: 20000 }, first, key);
  expect(repriced.key).toBe("key-2");
  expect(bookingCommand(original, repriced, key).key).toBe("key-3");
});
