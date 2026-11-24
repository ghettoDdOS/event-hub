// Compile-only consumer uses package exports, without Next.js or app env/auth.
import { createBrowserClient, createServerClient, ApiClientError } from "@eventhub/api-client";
import type { EventHubClient, Readiness } from "@eventhub/api-client";
import { csrfContextSchema } from "@eventhub/api-client/schemas";
import type {
  BookingAcceptance,
  BookingOrder,
  BookingOrderInput,
  CsrfContext,
  OperationDiagnostics,
} from "@eventhub/api-client/types";

const browser: EventHubClient = createBrowserClient({ baseURL: "https://api.example.test" });
const server = createServerClient({
  baseURL: "http://api:8080",
  cookieHeader: "eventhub_session=request-session",
});
const readiness: Promise<Readiness> = server.getReadiness({ signal: new AbortController().signal });
const csrf: Promise<CsrfContext> = browser.getCsrfContext();
const error: Error = new ApiClientError("schema");
const input: BookingOrderInput = {
  eventId: "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd",
  confirmedPriceMinor: 0,
  participants: [{ email: "guest@example.test", name: "Guest" }],
};
const booked: Promise<BookingAcceptance> = browser.createBookingOrder(input, {
  csrfToken: "fixture-csrf",
  idempotencyKey: "fixture-intent",
});
const order: Promise<BookingOrder> = booked.then(({ orderId }) => server.getBookingOrder(orderId));
const operation: Promise<OperationDiagnostics> = server.getOperationDiagnostics(input.eventId);
void [readiness, csrf, error, csrfContextSchema, order, operation];
