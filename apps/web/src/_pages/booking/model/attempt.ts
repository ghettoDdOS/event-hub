import { bookingOrderInputSchema } from "@eventhub/api-client/schemas";
import type { BookingOrderInput } from "@eventhub/api-client/types";

export function createBookingAttempt(newKey: () => string = () => crypto.randomUUID()) {
  let previous:
    | { input: BookingOrderInput; idempotencyKey: string; fingerprint: string }
    | undefined;
  return {
    prepare(value: BookingOrderInput) {
      const input = bookingOrderInputSchema.parse(value);
      const fingerprint = JSON.stringify(input);
      if (previous?.fingerprint !== fingerprint)
        previous = { input, fingerprint, idempotencyKey: newKey() };
      return previous;
    },
  };
}
