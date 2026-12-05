import { createServer } from "node:http";

import { respondBooking } from "./booking.ts";
import { respondCatalog } from "./catalog.ts";
import { respondWorkspace } from "./workspace.ts";

const requests: {
  cookie: string | null;
  authorization: string | null;
  forwarded: string | string[] | null;
  requestId: string;
}[] = [];
const unavailable = new Set<string | null>();
const browserOrigin = process.env.WEB_E2E_WEB_ORIGIN;
let sequence = 0;
const server = createServer((request, response) => {
  const url = new URL(request.url ?? "/", "http://fixture.test");
  response.setHeader("Content-Type", "application/json");
  response.setHeader("Cache-Control", "no-store");
  if (browserOrigin && request.headers.origin === browserOrigin) {
    response.setHeader("Access-Control-Allow-Origin", browserOrigin);
    response.setHeader("Access-Control-Allow-Credentials", "true");
    response.setHeader("Access-Control-Expose-Headers", "X-Request-ID");
    response.setHeader("Vary", "Origin");
  }
  if (url.pathname === "/_fixture/ready") {
    response.end("{}");
    return;
  }
  if (url.pathname === "/_fixture/requests") {
    const cookie = url.searchParams.get("cookie");
    response.end(JSON.stringify(requests.filter((item) => item.cookie === cookie)));
    return;
  }
  if (url.pathname === "/_fixture/unavailable" && request.method === "POST") {
    unavailable.add(url.searchParams.get("cookie"));
    response.end("{}");
    return;
  }
  if (respondCatalog(request, response, url)) return;
  if (respondWorkspace(request, response, url)) return;
  if (respondBooking(request, response, url)) return;
  if (url.pathname === "/api/identity/session" && request.method === "GET") {
    const requestId = `fixture-${++sequence}`;
    response.setHeader("X-Request-ID", requestId);
    response.setHeader("X-Robots-Tag", "noindex");
    if (request.headers.cookie === "eventhub_session=booking-account") {
      response.end(
        JSON.stringify({
          account: {
            accountId: "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd",
            name: "Booking Fixture",
            emailVerified: true,
            roles: ["participant"],
            employee: false,
          },
          email: "private-profile@example.test",
          csrf: { token: "private-fixture-session-token" },
        }),
      );
      return;
    }
    response.writeHead(401, { "Content-Type": "application/problem+json" }).end(
      JSON.stringify({
        type: "about:blank",
        title: "Authentication required",
        status: 401,
        code: "AUTHENTICATION_REQUIRED",
        requestId,
      }),
    );
    return;
  }
  if (url.pathname !== "/api/csrf" || request.method !== "GET") {
    response.writeHead(404).end("{}");
    return;
  }
  const cookie = request.headers.cookie ?? null;
  const requestId = `fixture-${++sequence}`;
  requests.push({
    cookie,
    authorization: request.headers.authorization ?? null,
    forwarded: request.headers["x-forwarded-for"] ?? null,
    requestId,
  });
  response.setHeader("X-Request-ID", requestId);
  if (unavailable.has(cookie)) {
    response.writeHead(503, { "Content-Type": "application/problem+json" });
    response.end(
      JSON.stringify({
        type: "about:blank",
        title: "private fixture diagnostic",
        status: 503,
        code: "UNAVAILABLE",
        requestId,
      }),
    );
    return;
  }
  response.setHeader("Set-Cookie", "eventhub_session=must-not-proxy; HttpOnly; Path=/");
  response.end(JSON.stringify({ token: `private-token-${requestId}-${cookie}` }));
});

server.listen(Number(process.env.WEB_E2E_API_PORT ?? 3227), "127.0.0.1");
for (const signal of ["SIGTERM", "SIGINT"]) {
  process.on(signal, () => server.close(() => process.exit(0)));
}
