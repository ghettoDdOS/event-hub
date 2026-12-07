import type { IncomingMessage, ServerResponse } from "node:http";

const eventId = "8bb589ff-680e-4323-8d55-89d81b62e86a";
const secondId = "7bb589ff-680e-4323-8d55-89d81b62e86a";
const instant = "2028-04-04T12:00:00Z";
const denied = new Map<string, number>();
const operationId = "9bb589ff-680e-4323-8d55-89d81b62e86a";
const firstRegistrationId = "6bb589ff-680e-4323-8d55-89d81b62e86a";

export function respondWorkspace(request: IncomingMessage, response: ServerResponse, url: URL) {
  if (url.pathname === "/_fixture/workspace-deny" && request.method === "POST") {
    denied.set(url.searchParams.get("session") ?? "", Number(url.searchParams.get("status")));
    response.end("{}");
    return true;
  }
  const isEvents = url.pathname === "/api/workspace/events";
  const isOperation = url.pathname === `/api/admin/operations/${operationId}`;
  const isOrders = url.pathname === "/api/me/orders";
  const isRegistrations = url.pathname === "/api/me/registrations";
  if (
    !isEvents &&
    !isOperation &&
    !isOrders &&
    !isRegistrations &&
    url.pathname !== `/api/events/${eventId}/participants`
  )
    return false;
  const session = request.headers.cookie?.match(/^eventhub_session=(workspace-[\w-]+)$/)?.[1];
  const authorized = session && (!isOperation || session.startsWith("workspace-admin-"));
  const status = (session && denied.get(session)) || (authorized ? 200 : 403);
  const requestId = status === 503 ? "0123456789abcdef0123456789abcdef" : "workspace-fixture";
  response.setHeader("X-Request-ID", requestId);
  response.setHeader("X-Robots-Tag", "noindex");
  if (status !== 200) {
    response.writeHead(status, { "Content-Type": "application/problem+json" });
    response.end(
      JSON.stringify({
        type: "about:blank",
        title: "internal workspace detail",
        status,
        code: status === 403 ? "ACCESS_DENIED" : "UNAVAILABLE",
        requestId,
      }),
    );
    return true;
  }
  if (isOperation) {
    response.end(
      JSON.stringify({
        operationId,
        kind: "payment.refund",
        stage: "started",
        code: "external_outcome_unknown",
        history: [
          {
            mode: "original",
            stage: "failed",
            code: "external_outcome_unknown",
            queuedAt: instant,
            updatedAt: instant,
          },
        ],
        historyTruncated: false,
      }),
    );
    return true;
  }
  const next = url.searchParams.has("cursor");
  if (isRegistrations) {
    response.end(
      JSON.stringify({
        items: session?.startsWith("workspace-colleague-")
          ? [
              {
                registrationId: next ? secondId : firstRegistrationId,
                orderId: eventId,
                eventId: secondId,
                status: next ? "cancelled" : "confirmed",
                createdAt: instant,
                eventStartsAt: instant,
                ...(url.searchParams.get("includeVenueTimeZone") === "true"
                  ? { eventTimeZone: next ? null : "Europe/Moscow" }
                  : {}),
                allowedActions: next ? [] : ["cancelRegistration"],
                refundStatus: next ? "processing" : "none",
              },
            ]
          : [],
        nextCursor:
          !next && session?.startsWith("workspace-colleague-") ? "registrations-next" : null,
      }),
    );
    return true;
  }
  if (isOrders) {
    const payer = session?.startsWith("workspace-payer-");
    response.end(
      JSON.stringify({
        items: payer
          ? [
              {
                orderId: next ? secondId : eventId,
                eventId: secondId,
                status: "confirmed",
                createdAt: instant,
                price: { unitPriceMinor: 19900, totalMinor: 19900, currency: "RUB" },
                paymentStatus: "succeeded",
                refundProcessing: next,
              },
            ]
          : [],
        nextCursor: payer && !next ? "personal-orders-next" : null,
      }),
    );
    return true;
  }
  if (isEvents) {
    const ru = url.searchParams.get("locale") === "ru";
    response.end(
      JSON.stringify({
        items: [
          {
            eventId: next ? secondId : eventId,
            title: next
              ? "Workspace second event"
              : ru
                ? "Рабочая конференция"
                : "Workspace conference",
            startsAt: instant,
            status: next ? "archived" : "hidden",
          },
        ],
        nextCursor: next ? null : "events-next",
      }),
    );
    return true;
  }
  const filter = url.searchParams.get("status");
  const item = (registrationId: string, name: string, status: string) => ({
    registrationId,
    name,
    status,
    email: `${name.replaceAll(" ", ".")}@example.test`,
    createdAt: instant,
  });
  response.end(
    JSON.stringify({
      eventId,
      capacity: 1,
      occupied: 2,
      overCapacity: true,
      items: next
        ? filter === "confirmed"
          ? [item(secondId, "Second private participant", "confirmed")]
          : []
        : filter === "confirmed"
          ? [item(eventId, "First private participant", "confirmed")]
          : [item(eventId, "Expired private participant", "expired")],
      nextCursor: next ? null : "participants-next",
    }),
  );
  return true;
}
