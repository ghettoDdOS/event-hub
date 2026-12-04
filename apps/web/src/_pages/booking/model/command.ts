import type { BookingOrderInput } from "@eventhub/api-client/types";

type Attempt = { payload: string; key: string };

export function bookingCommand(
  input: BookingOrderInput,
  previous: Attempt | null,
  newKey = () => crypto.randomUUID(),
): Attempt {
  const payload = JSON.stringify(input);
  return previous?.payload === payload ? previous : { payload, key: newKey() };
}
